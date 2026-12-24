<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\AddressChangeData;
use App\Data\Server\Migration\MigrationAddressData;
use App\Data\Server\Migration\MigrationCandidateData;
use App\Data\Server\Migration\MigrationChangesData;
use App\Data\Server\Migration\MigrationDestination;
use App\Data\Server\Migration\MigrationNetworkData;
use App\Data\Server\Migration\MigrationPlanData;
use App\Data\Server\Migration\MigrationPreviewData;
use App\Data\Server\Migration\MigrationStorageData;
use App\Data\Server\Migration\StorageChangeData;
use App\Data\Server\Proxmox\Migration\MigrationPreconditionData;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ServerFlagReason;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Service\Server\ServerFlaggedException;
use App\Models\Address;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Services\Backups\BackupArchiveService;
use App\Services\Nodes\NodeReachability;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Support\Anchor\AnchorMigrationProtocol;
use App\Support\Anchor\AnchorProtocol;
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
 * The storage and the network on the destination are the operator's pick, or
 * the ones of the same name ({@see MigrationStorageService},
 * {@see MigrationNetworkService}). The addresses follow when that network is
 * attached to every pool they are from. Otherwise they go back to their pool
 * and the server gets new ones from the network it lands on, which the operator
 * has to confirm: the guest's IP changes.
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
        private MigrationSpaceService $space,
        private MigrationStorageService $storages,
        private MigrationNetworkService $networks,
        private PortForwardService $forwards,
        private BackupArchiveService $archives,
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
                sourceNodeName: $source->display_name,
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
                $this->verdict($server, $target, $preconditions, MigrationTransport::Cluster)->candidate,
                $this->anchorRefusal($server, $target) === null
                    ? $this->verdict($server, $target, $preconditions, MigrationTransport::Anchor)->candidate
                    : null,
            ]))
            ->concat($anchorTargets->map(
                fn (Node $target) => $this->verdict($server, $target, $preconditions, MigrationTransport::Anchor)->candidate,
            ));

        $this->countBackupsLeftBehind($server, $candidates, $clusterTargets->concat($anchorTargets)->keyBy('id'));

        return new MigrationPlanData(
            sourceNodeId: $source->id,
            sourceNodeName: $source->display_name,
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
     * An install, a restore or another migration owns the guest's config while
     * it runs. Stacking a migration on top of one is how two chains end up
     * writing the same rows in an order neither of them chose.
     *
     * A server whose placement is flagged is refused for a different reason:
     * every Proxmox URL a migration builds is derived from `node_id`. Moving a
     * guest from a node it may not be on is not a migration, it is a guess. A
     * flag about a copy left on another node doesn't stop it.
     */
    public function assertMovable(Server $server): void
    {
        if ($server->lifecycle->isBusy()) {
            throw RefusedException::conflict(
                'server_busy',
                __('This server is busy. Wait for the operation in progress to finish before migrating it.'),
            );
        }

        if (! $server->hasGuest()) {
            throw RefusedException::conflict(
                'server_without_os',
                __('This server has no operating system yet, so there is no VM to migrate. Install one first.'),
            );
        }

        // A restore that isn't finished still has disks and settings to put back on this node.
        if ($server->placementInDoubt() || $server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
            throw new ServerFlaggedException($server);
        }

        if ($server->disks()->whereNotNull('moving_to_storage_id')->exists()) {
            throw RefusedException::conflict('disk_being_moved', __('A disk on this server is being moved. Wait for it to finish before migrating.'));
        }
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
    private function destination(
        Server $server,
        Node $target,
        ?MigrationTransport $transport,
        ?int $storageId,
        ?int $interfaceId,
    ): MigrationDestination {
        $preconditions = $this->client->setServer($server)->getPreconditions();
        $member = $this->sharesCluster($server->node, $target);
        $transport ??= $member ? MigrationTransport::Cluster : MigrationTransport::Anchor;

        if ($transport === MigrationTransport::Cluster && ! $member) {
            return $this->blocked($server, $target, $preconditions, $transport, __(":target isn't in this server's cluster, so Proxmox can't migrate the guest there.", ['target' => $target->display_name]));
        }

        return $this->verdict($server, $target, $preconditions, $transport, $storageId, $interfaceId);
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
     * The storage and network are the ones asked for, or the ones a move
     * without either would use.
     */
    public function preview(
        Server $server,
        Node $target,
        ?MigrationTransport $transport = null,
        ?int $storageId = null,
        ?int $interfaceId = null,
    ): MigrationPreviewData {
        $destination = $this->destination($server, $target, $transport, $storageId, $interfaceId);
        $candidate = $destination->candidate;
        $isBlocked = $candidate->disposition === MigrationDisposition::Blocked;

        $held = $this->held($server);

        $allocated = $candidate->disposition === MigrationDisposition::Reallocate
            ? $this->networks->allocation($server, $destination->interface)
            : null;
        $isReplaced = $allocated !== null;

        return new MigrationPreviewData(
            candidate: $candidate,
            preserved: $candidate->disposition === MigrationDisposition::Preserve ? $this->present($held) : [],
            released: $isReplaced ? $this->present($held) : [],
            allocated: $isReplaced ? $this->present($allocated) : [],
            isShortOnAddresses: $candidate->disposition === MigrationDisposition::Reallocate && ! $isReplaced,
            space: $candidate->transport === MigrationTransport::Anchor && ! $isBlocked
                ? $this->space->check($server, $target)
                : null,
            storages: $destination->storages->values()->all(),
            storageId: $destination->storage?->id,
            networks: $this->networks->options($server, $target)->all(),
            networkInterfaceId: $destination->interface?->id,
            changes: $isBlocked ? null : $this->changes($server, $target, $destination, $held, $allocated),
        );
    }

    /**
     * Re-run the verdict at commit time and hand back everything the caller
     * needs to act on it. One preflight call, because the answer has to be the
     * same one the rest of the decision is made from.
     *
     * Blocked when the storage still has to be picked: a caller that didn't
     * say has to be told, not given one.
     */
    public function resolve(
        Server $server,
        Node $target,
        ?MigrationTransport $transport = null,
        ?int $storageId = null,
        ?int $interfaceId = null,
    ): MigrationDestination {
        $destination = $this->destination($server, $target, $transport, $storageId, $interfaceId);

        return $destination->storageRefusal === null
            ? $destination
            : $this->blocked($server, $target, $destination->preconditions, $destination->candidate->transport, $destination->storageRefusal);
    }

    /**
     * What is different for the server after the move. Addresses are paired in
     * the order they're configured in: the primary one of each version first.
     *
     * @param  Collection<int, Address>  $held
     * @param  Collection<int, Address>|null  $allocated
     */
    private function changes(Server $server, Node $target, MigrationDestination $destination, Collection $held, ?Collection $allocated): MigrationChangesData
    {
        $backups = $server->backups()->successful()->with(['storage', 'server'])->get();

        return new MigrationChangesData(
            storages: collect($destination->storageMap)
                ->map(fn (string $to, string $from) => new StorageChangeData($from, $destination->storage->display_name ?? $to))
                ->values()
                ->all(),
            addresses: $allocated === null ? [] : AddressChangeData::pair($held, $allocated),
            ports: $this->forwards->changesOn($server, $destination->interface ?? $server->networkInterface),
            portForwardCount: $server->portForwards()->count(),
            backupCount: $backups->count(),
            strandedBackupCount: $backups
                ->groupBy('storage_id')
                ->filter(fn (Collection $onStorage) => ! $this->canRead($target, $onStorage->last()))
                ->sum(fn (Collection $onStorage) => $onStorage->count()),
        );
    }

    /**
     * Whether the node reads the backup's storage. Nodes that aren't in one
     * cluster can use the same backup server or share under two names, so
     * there the node is asked for the archive.
     */
    private function canRead(Node $node, Backup $backup): bool
    {
        if ($backup->storage->isLocal()) {
            return false;
        }

        if ($node->storages()->whereKey($backup->storage_id)->exists()) {
            return true;
        }

        return rescue(fn () => $this->archives->locateOn($node, $backup) !== null, false, report: false);
    }

    /**
     * The server's addresses, the primary one of each version first.
     *
     * @return Collection<int, Address>
     */
    private function held(Server $server): Collection
    {
        $primaries = [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id];

        return $server->addresses()->with('addressBlock.addressBlockGroup')->orderBy('ip')->get()->toBase()
            ->sortBy(fn (Address $address) => in_array($address->id, $primaries, true) ? 0 : 1)
            ->values();
    }

    private function verdict(
        Server $server,
        Node $target,
        MigrationPreconditionData $preconditions,
        MigrationTransport $transport,
        ?int $storageId = null,
        ?int $interfaceId = null,
    ): MigrationDestination {
        $anchor = $transport === MigrationTransport::Anchor;

        $blocked = fn (string $reason, ?Collection $storages = null) => $this->blocked($server, $target, $preconditions, $transport, $reason, $storages);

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
                return $blocked(__(":node is cut off from most of its cluster, so Proxmox can't start servers there. Try again once the cluster has quorum.", ['node' => $node->display_name]));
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
        } elseif ($server->node->cluster?->flagged_at !== null) {
            return $blocked(__("This cluster's members don't match the ones Convoy recorded, so :node may be in another cluster. Confirm the members on the node's page first.", ['node' => $target->display_name]));
        }

        $storages = $this->storages->options($server, $target, $transport, $preconditions);
        $placed = $this->placeDisks($server, $target, $transport, $preconditions, $storages, $storageId);

        if (is_string($placed)) {
            return $blocked($placed, $storages);
        }

        [$storage, $storageMap, $unpicked] = $placed;

        if (! $anchor) {
            // `allowed_nodes` and `not_allowed_nodes` are `qm migrate`'s
            // verdict on the source cluster's own members. A node outside it
            // is absent from both lists, and the Anchor transport doesn't go
            // through `qm migrate` even between members, so these questions
            // are only asked of this transport. A local storage the node
            // doesn't have is no obstacle once its disks go to another one.
            $reported = $preconditions->blockerFor($target->name);
            $blocker = $reported?->without($unpicked === null
                ? array_keys($storageMap)
                : $this->storages->toPlace($server, $target, $transport, $preconditions)->keys()->all());

            if ($blocker !== null) {
                return $blocked($blocker->summary() ?? __('Proxmox will not accept this node as a destination.'));
            }

            if ($reported === null && $preconditions->allowedNodes !== [] && ! in_array($target->name, $preconditions->allowedNodes, true)) {
                return $blocked(__('Proxmox will not accept this node as a destination.'));
            }
        }

        if ($server->networkInterface === null && $server->addresses()->exists()) {
            return $blocked(__('This server holds addresses but is not attached to a network interface. Attach it to one before migrating.'));
        }

        // Nothing pins a server without a bridge to one, so there is nothing
        // to match and nothing to strand. Whatever the guest's NIC references
        // is outside Convoy's model, so leave it alone.
        $network = $this->pickNetwork($server, $target, $interfaceId);

        if (is_string($network)) {
            return $blocked($network, $storages);
        }

        $keeps = $network->keepsAddresses ?? true;
        // `qm migrate` keeps the name of the bridge. Another one is written to
        // the config once the guest is there, and Proxmox doesn't start a guest
        // on a bridge the node doesn't have.
        $staysOnBridge = $network === null || $network->name === $server->networkInterface?->name;

        return new MigrationDestination(
            candidate: new MigrationCandidateData(
                nodeId: $target->id,
                nodeName: $target->display_name,
                nodeTags: $target->tags ?? [],
                disposition: $keeps ? MigrationDisposition::Preserve : MigrationDisposition::Reallocate,
                transport: $transport,
                estimatedTransferBytes: $anchor ? $server->disk : null,
                blockedReason: null,
                bridgeName: $network?->name,
                storageFreeBytes: $storages->firstWhere('id', $storage?->id)?->freeBytes,
                // The Anchor transport dumps, transfers and restores; there is
                // no supported way to do that without stopping the guest. A new
                // address only reaches it when cloud-init runs again.
                canMigrateOnline: ! $anchor && $preconditions->isRunning && $keeps && $staysOnBridge,
            ),
            preconditions: $preconditions,
            storage: $storage,
            interface: $network === null ? null : $this->networks->find($target, $network->id),
            storageMap: $storageMap,
            storageRefusal: $unpicked,
            storages: $storages,
        );
    }

    /**
     * The storage for the disks, where that moves them to one of another name,
     * and why it still has to be picked. A string is why the node can't take
     * them at all.
     *
     * @param  Collection<int, MigrationStorageData>  $options
     * @return string|array{?Storage, array<string, string>, ?string}
     */
    private function placeDisks(
        Server $server,
        Node $target,
        MigrationTransport $transport,
        MigrationPreconditionData $preconditions,
        Collection $options,
        ?int $storageId,
    ): string|array {
        $full = $this->storages->refusalForStaying($server, $target, $transport, $preconditions);

        if ($full !== null) {
            return $full;
        }

        if ($this->storages->toPlace($server, $target, $transport, $preconditions)->isEmpty()) {
            return [null, [], null];
        }

        if ($options->isEmpty()) {
            return __(':node has no storage for VM disks.', ['node' => $target->display_name]);
        }

        if ($options->every(fn (MigrationStorageData $option) => $option->refusal !== null)) {
            return $options->count() === 1
                ? (string) $options->first()->refusal
                : __('No storage with :size free.', ['size' => MigrationSpaceService::format((int) $server->disk)]);
        }

        $option = $storageId === null
            ? $this->storages->default($server, $target, $options)
            : $options->firstWhere('id', $storageId);

        if ($option === null) {
            return $storageId === null
                ? [null, [], __(':node has no storage named ":storage" with room for this server\'s disks. Pick one of its other storages.', ['node' => $target->display_name, 'storage' => $server->storage->name])]
                : __("The disks can't go to that storage on :node. Pick another one.", ['node' => $target->display_name]);
        }

        if ($option->refusal !== null) {
            return $option->refusal;
        }

        $storage = Storage::findOrFail($option->id);

        return [$storage, $this->storages->mapping($server, $target, $transport, $preconditions, $storage), null];
    }

    /** The network the server goes on, null for a server without one, or why it can't move. */
    private function pickNetwork(Server $server, Node $target, ?int $interfaceId): MigrationNetworkData|string|null
    {
        if ($server->networkInterface === null) {
            return null;
        }

        if ($interfaceId === null) {
            return $this->networks->default($server, $target) ?? $this->networks->refusalForAll($server, $target);
        }

        $interface = $this->networks->find($target, $interfaceId);

        if ($interface === null) {
            return __("That network isn't on :node. Pick another one.", ['node' => $target->display_name]);
        }

        $network = $this->networks->verdict($server, $interface);

        return $network->refusal ?? $network;
    }

    /** @param  ?Collection<int, MigrationStorageData>  $storages */
    private function blocked(
        Server $server,
        Node $target,
        MigrationPreconditionData $preconditions,
        MigrationTransport $transport,
        string $reason,
        ?Collection $storages = null,
    ): MigrationDestination {
        return new MigrationDestination(
            candidate: new MigrationCandidateData(
                nodeId: $target->id,
                nodeName: $target->display_name,
                nodeTags: $target->tags ?? [],
                disposition: MigrationDisposition::Blocked,
                transport: $transport,
                estimatedTransferBytes: $transport === MigrationTransport::Anchor ? $server->disk : null,
                blockedReason: $reason,
                bridgeName: null,
                storageFreeBytes: null,
                canMigrateOnline: false,
            ),
            preconditions: $preconditions,
            storages: $storages ?? new Collection,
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
                return __("Anchor isn't installed on :node. Both nodes need it to copy the guest across.", ['node' => $node->display_name]);
            }
        }

        if (! $this->advertises($source, AnchorMigrationProtocol::EXPORT_CAPABILITY)) {
            return __('Anchor on :source is too old to export a guest for migration. Upgrade it first.', ['source' => $source->display_name]);
        }

        if (! $this->advertises($target, AnchorMigrationProtocol::INSTALL_CAPABILITY)) {
            return __('Anchor on :target is too old to install a migrated guest. Upgrade it first.', ['target' => $target->display_name]);
        }

        if ($source->agentTrustedCa() !== null
            && $this->advertises($source, AnchorProtocol::TLS_CAPABILITY)
            && ! $this->advertises($target, AnchorMigrationProtocol::INSTALL_CA_CAPABILITY)) {
            return __('Anchor on :target is too old to download from :source. Upgrade it first.', ['target' => $target->display_name, 'source' => $source->display_name]);
        }

        return null;
    }

    private function advertises(Node $node, string $capability): bool
    {
        return in_array($capability, $node->agent_capabilities ?? [], true);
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
