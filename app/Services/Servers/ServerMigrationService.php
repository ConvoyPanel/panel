<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\MigrationAddressData;
use App\Data\Server\Migration\MigrationCandidateData;
use App\Data\Server\Migration\MigrationPlanData;
use App\Data\Server\Migration\MigrationPreviewData;
use App\Data\Server\Proxmox\Migration\MigrationPreconditionData;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Exceptions\Service\Address\InsufficientAddressesException;
use App\Models\Address;
use App\Models\AddressBlockGroup;
use App\Models\Backup;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Addresses\AddressAllocationService;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Images\OsProfiles;
use App\Services\Nodes\NodeReachability;
use App\Services\Nodes\StorageCapacityService;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Support\Anchor\AnchorMigrationProtocol;
use App\Support\Anchor\AnchorProtocol;
use App\Support\NameList;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Decides where a server may move and what that does to its addresses.
 *
 * Two facts are combined and neither is guessed. PVE's own preflight
 * (`GET /nodes/{node}/qemu/{vmid}/migrate`) says which members will take the
 * guest: storage availability, passed-through devices and HA affinity are its
 * answer, not something the panel re-derives. Convoy's pool-to-bridge pivot
 * says whether the addresses can follow. Neither is sufficient alone.
 *
 * The address verdict turns on how the destination's bridges differ:
 *
 *  - A bridge of the same name, attached to every pool the server's addresses
 *    live in: the address follows. This is the stretched-VLAN / shared-fabric
 *    case, and the one PVE's own model assumes.
 *  - A bridge of the same name that is *not* attached to those pools: refused.
 *    PVE treats same-named bridges as one network and Convoy does not, and the
 *    likeliest explanation is an incomplete topology model rather than two
 *    genuinely different networks. Attaching the pool is one click; putting a
 *    guest on an unroutable address is an outage.
 *  - No bridge of that name, but some other bridge that can supply what the
 *    server holds: the networks really are different, so the addresses go back
 *    to their pool and the server gets new ones. The guest's IP changes.
 *
 * Two transports. `qm migrate` reaches only members of the source's own
 * cluster, and can move a running guest. The Anchor transport reaches any node
 * with a capable Anchor: `vzdump` on the source, a direct node-to-node
 * download, `qmrestore` on the destination, and the guest down for all of it.
 * A member is offered both when Anchor on the two nodes can do it, so the
 * operator can still move a guest that Proxmox refuses to migrate. `qm
 * migrate` stays the default there. `qm remote-migrate` is not a third option;
 * docs/migration-anchor-contract.md records why.
 *
 * QEMU only. LXC has its own endpoint and none of this is wired to it.
 */
class ServerMigrationService
{
    public function __construct(
        private ProxmoxMigrationClient $client,
        private AddressReachabilityService $reachability,
        private AddressAllocationService $allocator,
        private MigrationSpaceService $space,
        private ConnectionInterface $connection,
        private StorageCapacityService $capacity,
        private NodeReachability $answering,
        private MediaEjectService $media,
    ) {}

    /**
     * Every node this server could be sent to, with a verdict each.
     *
     * One row per way to get there. A member of the cluster gets a `qm
     * migrate` row, and an Anchor row as well when Anchor on both nodes can
     * carry the guest. A node outside the cluster is listed even when it
     * cannot take the guest, because "pve7 has no Anchor" is something the
     * operator can act on and a missing row is not. A member's Anchor row is
     * left out when Anchor can't do it: its `qm migrate` row is already there
     * to say what is in the way.
     */
    public function plan(Server $server): MigrationPlanData
    {
        $source = $server->node;

        $clusterTargets = $this->clusterTargets($source);
        $anchorTargets = $this->anchorTargets($source);

        if ($clusterTargets->isEmpty() && $anchorTargets->isEmpty()) {
            return new MigrationPlanData(
                sourceNodeId: $source->id,
                sourceNodeName: $source->name,
                isRunning: false,
                localResources: [],
                transportsEjectingMedia: [],
                candidates: [],
                emptyReason: __('No other node is registered in Convoy.'),
            );
        }

        $preconditions = $this->client->setServer($server)->getPreconditions();

        $candidates = $clusterTargets
            ->flatMap(fn (Node $target) => array_filter([
                $this->verdict($server, $target, $preconditions, MigrationTransport::Cluster),
                $this->anchorRefusal($server, $target) === null
                    ? $this->verdict($server, $target, $preconditions, MigrationTransport::Anchor)
                    : null,
            ]))
            ->concat($anchorTargets->map(
                fn (Node $target) => $this->verdict($server, $target, $preconditions, MigrationTransport::Anchor),
            ));

        $this->countBackupsLeftBehind($server, $candidates, $clusterTargets->concat($anchorTargets)->keyBy('id'));

        return new MigrationPlanData(
            sourceNodeId: $source->id,
            sourceNodeName: $source->name,
            isRunning: $preconditions->isRunning,
            localResources: $preconditions->localResources,
            transportsEjectingMedia: $this->transportsEjectingMedia($server, $preconditions),
            candidates: $candidates->all(),
            emptyReason: null,
        );
    }

    /**
     * @param  Collection<int, MigrationCandidateData>  $candidates
     * @param  Collection<int, Node>  $targets  by ID
     */
    private function countBackupsLeftBehind(Server $server, Collection $candidates, Collection $targets): void
    {
        $backups = $server->backups()->successful()->with('storage')->get()
            ->filter(fn (Backup $backup) => $backup->isReadableOn($server->node));

        foreach ($candidates as $candidate) {
            $target = $targets->get($candidate->nodeId);

            $candidate->backupsLeftBehind = $target === null
                ? 0
                : $backups->reject(fn (Backup $backup) => $backup->isReadableOn($target))->count();
        }
    }

    /**
     * An Anchor copy leaves every mounted ISO behind. `qm migrate` keeps one
     * on a storage that both nodes share.
     *
     * @return list<MigrationTransport>
     */
    private function transportsEjectingMedia(Server $server, MigrationPreconditionData $preconditions): array
    {
        $mounted = $this->media->mounted($server);

        return array_values(array_filter([
            $mounted !== [] ? MigrationTransport::Anchor : null,
            array_intersect($mounted, $preconditions->localMedia()) !== [] ? MigrationTransport::Cluster : null,
        ]));
    }

    /**
     * Whether `qm migrate` can reach this node: it has to be a member of the
     * source's own cluster.
     */
    public function sharesCluster(Node $source, Node $target): bool
    {
        $cluster = $source->cluster;

        return $cluster !== null
            && ! $cluster->isStandalone()
            && $target->cluster_id === $cluster->id;
    }

    /**
     * The verdict for one destination over the transport the operator picked,
     * or over the default one when they didn't: `qm migrate` for a member,
     * the Anchor transport for any other node.
     *
     * A member Proxmox refuses doesn't fall back to Anchor on its own. The
     * Anchor copy stops the guest for the whole transfer and gives it a new
     * VMID, which a caller has to ask for rather than find out about.
     */
    private function candidate(
        Server $server,
        Node $target,
        MigrationPreconditionData $preconditions,
        ?MigrationTransport $transport,
    ): MigrationCandidateData {
        $member = $this->sharesCluster($server->node, $target);
        $transport ??= $member ? MigrationTransport::Cluster : MigrationTransport::Anchor;

        if ($transport === MigrationTransport::Cluster && ! $member) {
            return $this->blocked($server, $target, $transport, __(":target isn't in this server's cluster, so Proxmox can't migrate the guest there.", ['target' => $target->name]));
        }

        return $this->verdict($server, $target, $preconditions, $transport);
    }

    /**
     * @return Collection<int, Node>
     */
    private function clusterTargets(Node $source): Collection
    {
        $cluster = $source->cluster;

        if ($cluster === null || $cluster->isStandalone()) {
            return new Collection;
        }

        return Node::query()
            ->where('cluster_id', $cluster->id)
            ->whereKeyNot($source->id)
            ->orderBy('name')
            ->get();
    }

    /**
     * Every other node, whether or not it can actually take the guest.
     *
     * @return Collection<int, Node>
     */
    private function anchorTargets(Node $source): Collection
    {
        $cluster = $source->cluster;
        $clustered = $cluster !== null && ! $cluster->isStandalone();

        return Node::query()
            ->whereKeyNot($source->id)
            ->when($clustered, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner
                    ->whereNull('cluster_id')
                    ->orWhere('cluster_id', '!=', $cluster->id),
            ))
            ->orderBy('name')
            ->get();
    }

    /**
     * The verdict for one destination, resolved down to the actual addresses.
     */
    public function preview(Server $server, Node $target, ?MigrationTransport $transport = null): MigrationPreviewData
    {
        $candidate = $this->candidate(
            $server,
            $target,
            $this->client->setServer($server)->getPreconditions(),
            $transport,
        );

        $space = $candidate->transport === MigrationTransport::Anchor && $candidate->disposition !== MigrationDisposition::Blocked
            ? $this->space->check($server, $target)
            : null;

        $held = $server->addresses()->with('addressBlock.addressBlockGroup')->get();

        if ($candidate->disposition !== MigrationDisposition::Reallocate) {
            return new MigrationPreviewData(
                candidate: $candidate,
                preserved: $candidate->disposition === MigrationDisposition::Preserve
                    ? $this->present($held)
                    : [],
                released: [],
                allocated: [],
                isShortOnAddresses: false,
                space: $space,
            );
        }

        $interface = $this->reallocationInterface($server, $target, $held);
        $counts = $this->versionCounts($held);

        $allocated = $interface === null
            ? null
            : $this->previewAllocation($interface->id, $counts[0], $counts[1], $server->vlan_tag);

        return new MigrationPreviewData(
            candidate: $candidate,
            preserved: [],
            released: $this->present($held),
            allocated: $allocated === null ? [] : $this->present($allocated),
            isShortOnAddresses: $allocated === null,
            space: $space,
        );
    }

    /**
     * Re-run the verdict at commit time and hand back everything the caller
     * needs to act on it. One preflight call, because the answer has to be the
     * same one the rest of the decision is made from.
     *
     * @return array{MigrationCandidateData, ?NetworkInterface, bool} verdict, destination bridge, whether the guest is running
     */
    public function resolve(Server $server, Node $target, ?MigrationTransport $transport = null): array
    {
        $preconditions = $this->client->setServer($server)->getPreconditions();
        $candidate = $this->candidate($server, $target, $preconditions, $transport);

        if ($candidate->disposition === MigrationDisposition::Blocked) {
            return [$candidate, null, $preconditions->isRunning];
        }

        $held = $server->addresses()->with('addressBlock')->get();

        $interface = $candidate->disposition === MigrationDisposition::Preserve
            ? $this->sameNamedBridge($server, $target)
            : $this->reallocationInterface($server, $target, $held);

        return [$candidate, $interface, $preconditions->isRunning];
    }

    /**
     * Free addresses on $interface, enough to replace what the server holds.
     * Runs the real allocator, so what it hands back is what a commit would.
     *
     * @return Collection<int, Address>
     *
     * @throws InsufficientAddressesException
     */
    public function allocateReplacements(Server $server, NetworkInterface $interface): Collection
    {
        [$ipv4, $ipv6] = $this->versionCounts($server->addresses()->with('addressBlock')->get());

        return $this->allocator->handle($interface->id, $ipv4, $ipv6, $server->vlan_tag);
    }

    private function verdict(
        Server $server,
        Node $target,
        MigrationPreconditionData $preconditions,
        MigrationTransport $transport,
    ): MigrationCandidateData {
        $bridge = $this->sameNamedBridge($server, $target);
        $anchor = $transport === MigrationTransport::Anchor;

        $blocked = fn (string $reason) => $this->blocked($server, $target, $transport, $reason);

        // PVE first: there is no point telling an operator their addresses
        // would follow to a node that will not take the guest at all. A passed
        // through device blocks both transports, for different reasons that
        // amount to the same thing: `qm migrate` refuses outright, and an
        // archive restored elsewhere would reference a device that is not
        // there.
        if (! $target->is_accepting_servers) {
            return $blocked(__("This node isn't taking new servers."));
        }

        if ($this->answering->isDown($target)) {
            return $blocked(__("This node isn't answering."));
        }

        foreach ([$server->node, $target] as $node) {
            if ($node->has_quorum === false) {
                return $blocked(__(":node is cut off from most of its cluster, so Proxmox can't start servers there. Try again once the cluster has quorum.", ['node' => $node->name]));
            }
        }

        if ($preconditions->localResources !== []) {
            return $blocked(__('Proxmox will not migrate this guest anywhere while :local_resources is passed through to it.', ['local_resources' => implode(', ', $preconditions->localResources)]));
        }

        if ($anchor) {
            $refusal = $this->anchorRefusal($server, $target);

            if ($refusal !== null) {
                return $blocked($refusal);
            }
        } else {
            if ($server->node->cluster?->flagged_at !== null) {
                return $blocked(__("This cluster's members don't match the ones Convoy recorded, so :node may be in another cluster. Confirm the members on the node's page first.", ['node' => $target->name]));
            }

            // `allowed_nodes` and `not_allowed_nodes` are `qm migrate`'s
            // verdict on the source cluster's own members. A node outside it
            // is absent from both lists, and the Anchor transport doesn't go
            // through `qm migrate` even between members, so these questions
            // are only asked of this transport.
            $blocker = $preconditions->blockerFor($target->name);

            if ($blocker !== null) {
                return $blocked($blocker->summary() ?? __('Proxmox will not accept this node as a destination.'));
            }

            if ($preconditions->allowedNodes !== [] && ! in_array($target->name, $preconditions->allowedNodes, true)) {
                return $blocked(__('Proxmox will not accept this node as a destination.'));
            }
        }

        $full = $this->storageRefusal($server, $target, $transport);

        if ($full !== null) {
            return $blocked($full);
        }

        $held = $server->addresses()->with('addressBlock')->get();
        $sourceBridge = $server->networkInterface?->name;

        if ($sourceBridge === null) {
            // Nothing pins the server to a bridge, so there is nothing to
            // match and nothing to strand. Whatever the guest's NIC references
            // is outside Convoy's model, so leave it alone.
            return $held->isEmpty()
                ? $this->preserve($server, $target, null, $preconditions, $transport)
                : $blocked(__('This server holds addresses but is not attached to a network interface. Attach it to one before migrating.'));
        }

        if ($bridge !== null) {
            // The NIC keeps its tag when the bridge name does, and Proxmox
            // won't start a tagged guest on a bridge that can't carry it.
            $tag = $server->networkInterface->effectiveVlanTag($server->vlan_tag) ?? $server->vlan_tag;

            if ($tag !== null && ! $bridge->carriesVlan($tag)) {
                return $blocked(__(
                    '":bridge" on :node doesn\'t carry VLAN :tag, which this server uses. Make the bridge VLAN-aware in Proxmox and allow that tag.',
                    ['bridge' => $sourceBridge, 'node' => $target->name, 'tag' => $tag],
                ));
            }

            $stranded = $this->reachability->unreachableGroupsFor($server, $bridge);

            if ($stranded->isEmpty()) {
                return $this->preserve($server, $target, $bridge, $preconditions, $transport);
            }

            return $blocked(__(
                '":bridge" on :target is not attached to :pools. Attach the pool to that bridge, or rename the bridge if it fronts a different network.',
                [
                    'bridge' => $sourceBridge,
                    'target' => $target->name,
                    'pools' => NameList::join($stranded->map(fn (AddressBlockGroup $group) => '"'.$group->name.'"')),
                ],
            ));
        }

        // No bridge of that name on the destination. PVE would migrate the
        // config offline and then fail to start the guest, so the NIC has to be
        // rewritten, which means the addresses cannot follow either.
        if ($held->isEmpty()) {
            return $blocked(__(':target has no bridge named ":source_bridge", and Convoy knows of no other bridge there to move this server onto.', ['target' => $target->name, 'source_bridge' => $sourceBridge]));
        }

        $replacement = $this->reallocationInterface($server, $target, $held);

        if ($replacement === null && $server->vlan_tag !== null) {
            return $blocked(__(
                ':node has no bridge named ":bridge", and no bridge there that carries VLAN :tag has enough free addresses to replace this server\'s.',
                ['node' => $target->name, 'bridge' => $sourceBridge, 'tag' => $server->vlan_tag],
            ));
        }

        if ($replacement === null) {
            return $blocked(__(":target has no bridge named \":source_bridge\", and no bridge there has enough free addresses to replace this server's.", ['target' => $target->name, 'source_bridge' => $sourceBridge]));
        }

        // New addresses make cloud-init set the guest up again unless Convoy
        // can leave a snippet for it. See ProvisioningService::keepFirstBootSetup().
        $refusal = OsProfiles::isWindows($server->imageDefinition->ostype ?? '')
            ? null
            : ProvisioningService::snippetRefusal($target);

        if ($refusal !== null) {
            return $blocked(__(":refusal Without it, new addresses would reset the server's password and SSH host keys.", ['refusal' => $refusal]));
        }

        return new MigrationCandidateData(
            nodeId: $target->id,
            nodeName: $target->name,
            nodeTags: $target->tags ?? [],
            disposition: MigrationDisposition::Reallocate,
            transport: $transport,
            estimatedTransferBytes: $anchor ? $server->disk : null,
            blockedReason: null,
            bridgeName: $replacement->name,
            // A new address only reaches the guest when cloud-init re-runs, so
            // the guest is stopped for the move whatever its current state.
            canMigrateOnline: false,
        );
    }

    private function blocked(Server $server, Node $target, MigrationTransport $transport, string $reason): MigrationCandidateData
    {
        return new MigrationCandidateData(
            nodeId: $target->id,
            nodeName: $target->name,
            nodeTags: $target->tags ?? [],
            disposition: MigrationDisposition::Blocked,
            transport: $transport,
            estimatedTransferBytes: $transport === MigrationTransport::Anchor ? $server->disk : null,
            blockedReason: $reason,
            bridgeName: $this->sameNamedBridge($server, $target)?->name,
            canMigrateOnline: false,
        );
    }

    private function preserve(
        Server $server,
        Node $target,
        ?NetworkInterface $bridge,
        MigrationPreconditionData $preconditions,
        MigrationTransport $transport,
    ): MigrationCandidateData {
        return new MigrationCandidateData(
            nodeId: $target->id,
            nodeName: $target->name,
            nodeTags: $target->tags ?? [],
            disposition: MigrationDisposition::Preserve,
            transport: $transport,
            estimatedTransferBytes: $transport === MigrationTransport::Anchor ? $server->disk : null,
            blockedReason: null,
            bridgeName: $bridge?->name,
            // The Anchor transport dumps, transfers and restores; there is no
            // supported way to do that without stopping the guest, so it never
            // matters that the guest happens to be running now.
            canMigrateOnline: $transport === MigrationTransport::Cluster && $preconditions->isRunning,
        );
    }

    /**
     * Why this node cannot take the guest over Anchor, or null if it can.
     *
     * Ordered so the operator is told the thing they can fix. Enrollment
     * first, because it is the one with a single remedy and the one that makes
     * every later question unanswerable. The capability checks are separate
     * from enrollment on purpose: an enrolled Anchor that has not been built
     * for migration would accept the install and finish it by running
     * `qm template` on the guest, which is not a failure the panel can detect
     * afterwards.
     */
    public function anchorRefusal(Server $server, Node $target): ?string
    {
        $source = $server->node;

        foreach ([$source, $target] as $node) {
            if (! $node->hasAnchor()) {
                return __("Anchor isn't installed on :node. Both nodes need it to copy the guest across.", ['node' => $node->name]);
            }
        }

        if (! $this->advertises($source, AnchorMigrationProtocol::EXPORT_CAPABILITY)) {
            return __('Anchor on :source is too old to export a guest for migration. Upgrade it first.', ['source' => $source->name]);
        }

        if (! $this->advertises($target, AnchorMigrationProtocol::INSTALL_CAPABILITY)) {
            return __('Anchor on :target is too old to install a migrated guest. Upgrade it first.', ['target' => $target->name]);
        }

        if ($source->agentTrustedCa() !== null
            && $this->advertises($source, AnchorProtocol::TLS_CAPABILITY)
            && ! $this->advertises($target, AnchorMigrationProtocol::INSTALL_CA_CAPABILITY)) {
            return __('Anchor on :target is too old to download from :source. Upgrade it first.', ['target' => $target->name, 'source' => $source->name]);
        }

        if ($this->destinationStorage($server, $target) === null) {
            return __(":target has no storage named \":storage\" for the guest's disks to be restored onto.", ['target' => $target->name, 'storage' => $server->storage->name]);
        }

        return null;
    }

    /**
     * The storage on $target the guest's disks are restored onto.
     *
     * Matched by name, which is the same rule the bridge check already uses
     * and for the same reason: `storage.cfg` names are how a Proxmox operator
     * says "these two are the same thing", and the panel is in no position to
     * decide that `local-lvm` and `fast-nvme` are interchangeable.
     */
    public function destinationStorage(Server $server, Node $target): ?Storage
    {
        return $target->storages()
            ->where('storages.name', $server->storage->name)
            ->first();
    }

    /**
     * Why the target's storage can't take the guest's disks, or null when it
     * can. The same limits as a new server or disk there.
     *
     * An Anchor copy restores every disk onto one storage. `qm migrate` moves
     * each local disk to the storage of the same name, and leaves the shared
     * ones where they are.
     */
    private function storageRefusal(Server $server, Node $target, MigrationTransport $transport): ?string
    {
        $disks = $server->disks()->with('storage')->get();

        if ($transport === MigrationTransport::Anchor) {
            $storage = $this->destinationStorage($server, $target);

            return $storage === null
                ? null
                : $this->capacity->rejects($target, $storage, (int) $disks->sum('size'));
        }

        foreach ($disks->reject(fn (ServerDisk $disk) => (bool) $disk->storage->is_pve_shared)->groupBy('storage_id') as $onStorage) {
            $storage = $target->storages()->where('storages.name', $onStorage->first()->storage->name)->first();
            $refusal = $storage === null
                ? null
                : $this->capacity->rejects($target, $storage, (int) $onStorage->sum('size'));

            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    private function advertises(Node $node, string $capability): bool
    {
        return in_array($capability, $node->agent_capabilities ?? [], true);
    }

    private function sameNamedBridge(Server $server, Node $target): ?NetworkInterface
    {
        $name = $server->networkInterface?->name;

        return $name === null ? null : NetworkInterface::query()
            ->where('is_missing', false)
            ->where('node_id', $target->id)
            ->where('name', $name)
            ->first();
    }

    /**
     * The first bridge on $target that could supply replacements for everything
     * the server holds, and that carries the server's VLAN when it has one of
     * its own. Ordered by id so the answer is stable between the
     * preview and the commit.
     *
     * @param  Collection<int, Address>  $held
     */
    private function reallocationInterface(Server $server, Node $target, Collection $held): ?NetworkInterface
    {
        [$ipv4, $ipv6] = $this->versionCounts($held);

        return NetworkInterface::query()
            ->where('is_missing', false)
            ->where('node_id', $target->id)
            ->orderBy('id')
            ->get()
            ->filter(function (NetworkInterface $interface) use ($server) {
                $tag = $server->vlan_tag ?? $interface->vlan_tag;

                return $tag === null || $interface->carriesVlan($tag);
            })
            ->first(fn (NetworkInterface $interface) => $this->previewAllocation($interface->id, $ipv4, $ipv6, $server->vlan_tag) !== null);
    }

    /**
     * What the allocator would hand out, without handing it out.
     *
     * Runs the allocator for real inside a transaction and rolls it back, so
     * the preview is the allocator's own answer rather than a second
     * implementation of its rules. Minted rows are undone with it. Nothing is
     * reserved: a concurrent allocation can still take one of these, which is
     * why the commit path allocates again rather than trusting this.
     *
     * @return Collection<int, Address>|null null when the interface is short
     */
    private function previewAllocation(int $interfaceId, int $ipv4, int $ipv6, ?int $vlanTag = null): ?Collection
    {
        if ($ipv4 === 0 && $ipv6 === 0) {
            return new Collection;
        }

        $this->connection->beginTransaction();

        try {
            $allocated = $this->allocator->handle($interfaceId, $ipv4, $ipv6, $vlanTag)
                ->each(fn (Address $address) => $address->loadMissing('addressBlock.addressBlockGroup'));

            // Touch every accessor the preview reads while the rows still
            // exist, so the rollback cannot pull a lazy load out from under it.
            return $allocated->values();
        } catch (InsufficientAddressesException) {
            return null;
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * @param  Collection<int, Address>  $addresses
     * @return array{int, int} v4 count, v6 count
     */
    private function versionCounts(Collection $addresses): array
    {
        return [
            $addresses->filter(fn (Address $address) => $address->version === AddressVersion::IPv4)->count(),
            $addresses->filter(fn (Address $address) => $address->version === AddressVersion::IPv6)->count(),
        ];
    }

    /**
     * @param  Collection<int, Address>  $addresses
     * @return array<int, MigrationAddressData>
     */
    private function present(Collection $addresses): array
    {
        return $addresses->map(fn (Address $address) => MigrationAddressData::fromModel($address))->all();
    }
}
