<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ServerResourceData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProxmoxLock;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\AddressBlockGroup;
use App\Models\Cluster;
use App\Models\FirewallPolicy;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\SystemActor;
use App\Services\Addresses\AddressReachabilityService;
use App\Services\Audit\AuditLogger;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\PortForwardService;
use App\Services\Servers\ServerAddressChangeService;
use App\Services\Servers\UnfinishedMigrationService;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Reconciles where Convoy says each server lives against where the cluster
 * says its guest is actually running.
 *
 * PVE moves guests without asking: HA recovery steals a dead node's config
 * files and cold-starts the guests elsewhere, and planned migrations do the
 * same cooperatively. The vmid never changes and `/cluster/resources` reports
 * the authoritative placement, so the poll that already fetches it hands the
 * unfiltered guest list here and this compares it against `servers.node_id` --
 * the column every Proxmox API URL is derived from, which is exactly why a
 * stale value quietly breaks power actions, stat sync, and firewall writes.
 *
 * Same temperament as {@see ClusterIdentityService}: act only on the
 * unambiguous case -- same cluster, vmid unique, identity confirmed, target
 * registered -- and flag the server for a human on anything else. Within one
 * cluster the (cluster, vmid) pair is already an identity PVE itself enforces;
 * the recorded SMBIOS UUID (see GuestIdentityService) is checked on top when
 * the server has one, and its absence is not suspicious -- a server built
 * before it was recorded may not have been looked at yet.
 *
 * Re-homing also re-points `network_interface_id`, because bridges are
 * per-node rows and PVE's own model is that same-named bridges on different
 * nodes are the same network -- resolution by name is not an approximation
 * of PVE's behavior, it *is* PVE's behavior. A guest recovered onto a node
 * with no same-named bridge could not have been started by PVE either; that
 * case clears the link and flags rather than guessing.
 *
 * The name match is where PVE's model stops and Convoy's begins. PVE has no
 * opinion about which subnets live on a bridge; Convoy does, in
 * `address_block_group_to_network_interface`. So re-homing also re-checks
 * {@see AddressReachabilityService} against the bridge it matched, and flags
 * when the server's addresses are not routable from it.
 *
 * Every flag raised here is re-checked on each poll and cleared once its
 * condition is gone: the guest back on the recorded node, the node
 * registered, the duplicate row deleted, the bridge added, the pool attached.
 */
class ServerPlacementService
{
    public function __construct(
        private GuestIdentityService $identity,
        private AuditLogger $audit,
        private ConnectionInterface $connection,
        private AddressReachabilityService $reachability,
        private PortForwardService $forwards,
        private ServerAddressChangeService $changes,
    ) {}

    /**
     * @param  Collection<int, ServerResourceData>  $guests  every guest in the
     *                                                       snapshot, unfiltered -- each row carries the node it is actually on
     */
    public function reconcile(?Cluster $cluster, Collection $guests): void
    {
        // Standalone scopes have nowhere for a guest to move to, an unresolved
        // node has no scope to compare within, and a flagged cluster's identity
        // is itself in doubt -- re-homing on top of that would compound a guess.
        if ($cluster === null || $cluster->isStandalone() || $cluster->flagged_at !== null) {
            return;
        }

        // Every member's poll sees the whole cluster, so N nodes would run
        // this N times a minute; the first poll of the cycle does the work.
        $lock = Cache::lock("cluster:{$cluster->id}:server-placement", 55);

        if (! $lock->get()) {
            return;
        }

        try {
            $this->reconcileScope($cluster, $guests);
        } finally {
            $lock->release();
        }
    }

    /**
     * Clear the flag a migration raises when it couldn't confirm the source
     * deleted its copy, once that node answers without the VMID. Runs for
     * standalone nodes too, unlike {@see reconcile()}: an Anchor migration
     * usually leaves one.
     *
     * The guest isn't deleted here, even when it is still there. The panel
     * lost track of it during an outage, and in that time someone may have
     * started it again. That is for an admin to decide.
     *
     * @param  Collection<int, ServerResourceData>  $guests  the snapshot `$node` just answered with
     */
    public function settleMigrationSources(Node $node, Collection $guests): void
    {
        $servers = Server::query()
            ->where('flag_reason', ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED)
            ->get()
            ->filter(fn (Server $server): bool => (int) ($server->flag_properties['node_id'] ?? 0) === $node->id);

        foreach ($servers as $server) {
            $vmid = (int) ($server->flag_properties['vmid'] ?? 0);

            // On a cluster the snapshot lists every member's guests, and a
            // VMID is unique across them, so the copy counts wherever it is.
            $copy = $guests->first(fn (ServerResourceData $guest): bool => $guest->vmid === $vmid);

            if ($copy === null) {
                ServerMigrationTransfer::query()
                    ->whereBelongsTo($server)
                    ->where('source_node_id', $node->id)
                    ->where('source_vmid', $vmid)
                    ->whereNotNull('source_destroy_requested_at')
                    ->whereNull('source_destroyed_at')
                    ->update(['source_destroyed_at' => now()]);
                $server->clearFlag();

                continue;
            }

            $isRunning = $copy->status === PowerState::RUNNING->value;

            if ($isRunning !== (bool) ($server->flag_properties['is_running'] ?? false)) {
                $server->raiseFlag(ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED, [
                    ...Arr::except($server->flag_properties, 'is_running'),
                    ...($isRunning ? ['is_running' => true] : []),
                ]);
            }
        }
    }

    /**
     * Flag this node's servers whose VM is gone, and unflag the ones whose VM
     * is back. Runs for standalone nodes too: a node that was reinstalled and
     * enrolled again answers normally and has none of its servers.
     *
     * The snapshot only says which servers to ask about. A server is flagged
     * once its node answers that there is no VM with its VMID, so an answer
     * that left guests out doesn't flag any.
     *
     * @param  Collection<int, ServerResourceData>  $guests  the snapshot `$node` just answered with
     */
    public function settleMissingGuests(Node $node, ?Cluster $cluster, Collection $guests): void
    {
        // Then it's in doubt which node this is.
        if ($cluster?->flagged_at !== null) {
            return;
        }

        $clustered = $cluster !== null && ! $cluster->isStandalone();
        $present = $guests
            ->filter(fn (ServerResourceData $guest): bool => $clustered || $guest->nodeName === $node->name)
            ->keyBy(fn (ServerResourceData $guest): int => $guest->vmid);

        $servers = Server::query()
            ->where('node_id', $node->id)
            ->whereIn('lifecycle', ServerLifecycle::usable())
            ->get()
            // Those two are about something else that has to be dealt with first.
            ->reject(fn (Server $server): bool => in_array($server->flag_reason, [
                ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED,
                ServerFlagReason::RESTORE_INCOMPLETE,
            ], true));

        foreach ($servers as $server) {
            $server->setRelation('node', $node);

            // Its VM is on the node it was moved to, and the failed migration says so.
            if (UnfinishedMigrationService::isSwitchPending($server)) {
                if ($server->flag_reason === ServerFlagReason::GUEST_MISSING) {
                    $server->clearFlag();
                }

                continue;
            }

            if ($present->has($server->vmid) !== ($server->flag_reason === ServerFlagReason::GUEST_MISSING)) {
                continue;
            }

            try {
                $owner = $this->identity->identify($server);
            } catch (ConvoyRequestException|ConnectionException) {
                continue;
            }

            $this->settleGuest($server, $node, $owner);
        }
    }

    private function settleGuest(Server $server, Node $node, VmidOwner $owner): void
    {
        $isFlagged = $server->flag_reason === ServerFlagReason::GUEST_MISSING;
        $properties = ['vmid' => $server->vmid, 'node' => $node->name];

        if (! $isFlagged) {
            // A rebuild, a move or a restore can have started since the
            // servers were read, and has the VM gone for a moment.
            $isUnchanged = Server::query()
                ->whereKey($server->id)
                ->whereIn('lifecycle', ServerLifecycle::usable())
                ->where('node_id', $node->id)
                ->where('vmid', $server->vmid)
                ->exists();

            if ($owner === VmidOwner::NO_GUEST && $isUnchanged) {
                $server->raiseFlag(ServerFlagReason::GUEST_MISSING, $properties);
            }

            return;
        }

        match ($owner) {
            VmidOwner::THIS_SERVER => $server->clearFlag(),
            // It's on another member, which reconcile() deals with.
            VmidOwner::NO_GUEST => null,
            default => $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, $properties),
        };
    }

    /**
     * @param  Collection<int, ServerResourceData>  $guests
     */
    private function reconcileScope(Cluster $cluster, Collection $guests): void
    {
        $reported = $guests
            ->filter(fn (ServerResourceData $guest): bool => ! $guest->isTemplate && $guest->nodeName !== null)
            ->keyBy(fn (ServerResourceData $guest): int => $guest->vmid);

        $servers = Server::query()
            ->whereHas('node', fn (Builder $query) => $query->where('cluster_id', $cluster->id))
            ->with(['node', 'networkInterface'])
            ->get();

        $vmidCounts = $servers->countBy('vmid');

        foreach ($servers as $server) {
            $guest = $reported->get($server->vmid);

            // A guest missing from the snapshot entirely isn't a placement
            // question; see settleMissingGuests().
            if ($guest === null) {
                continue;
            }

            if ($guest->nodeName === $server->node->name) {
                $this->recheckInPlace($server);

                continue;
            }

            if ($vmidCounts[$server->vmid] > 1) {
                $server->raiseFlag(ServerFlagReason::DUPLICATE_VMID, [
                    'vmid' => $server->vmid,
                    'node' => $guest->nodeName,
                ]);

                continue;
            }

            // Mid-migration the guest is transiently visible on the target;
            // the next poll sees where it actually ended up.
            if ($guest->lockStatus === ProxmoxLock::MIGRATE) {
                continue;
            }

            $target = Node::query()
                ->where('cluster_id', $cluster->id)
                ->where('name', $guest->nodeName)
                ->first();

            if ($target === null) {
                $server->raiseFlag(ServerFlagReason::UNREGISTERED_NODE, [
                    'vmid' => $server->vmid,
                    'node' => $guest->nodeName,
                ]);

                continue;
            }

            $confirmed = $this->confirmIdentity($server, $target);

            // null: the target could not be asked right now. Not evidence of
            // anything -- leave the row alone and let a later poll decide.
            if ($confirmed === null) {
                continue;
            }

            if (! $confirmed) {
                $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, [
                    'vmid' => $server->vmid,
                    'node' => $guest->nodeName,
                ]);

                continue;
            }

            $this->rehome($server, $target);
        }
    }

    /**
     * Whether the guest on the target node is the same machine this row
     * describes. True when the stamped SMBIOS UUID matches, or when the server
     * predates stamping (the (cluster, vmid) pair is then the identity, which
     * PVE itself enforces unique). Null when the config cannot be fetched.
     */
    private function confirmIdentity(Server $server, Node $target): ?bool
    {
        if ($server->smbios_uuid === null) {
            return true;
        }

        try {
            $owner = $this->identity->identify($server, $target);
        } catch (ConvoyRequestException|ConnectionException) {
            return null;
        }

        return $owner === VmidOwner::NO_GUEST ? null : $owner === VmidOwner::THIS_SERVER;
    }

    /**
     * Look again at the guests the servers on a node are flagged for not recognizing, and clear
     * the flag of a server whose own guest is back. Also for a standalone node, which
     * {@see reconcile()} skips.
     */
    public function recheckIdentities(Node $node): void
    {
        $node->servers()
            ->where('flag_reason', ServerFlagReason::IDENTITY_MISMATCH)
            ->get()
            // The flag is about a guest on another member of the cluster.
            ->filter(fn (Server $server): bool => ($server->flag_properties['node'] ?? $node->name) === $node->name)
            ->each(function (Server $server) use ($node) {
                try {
                    $this->identity->check($server->setRelation('node', $node));
                } catch (ConvoyRequestException|ConnectionException) {
                    // A later poll asks again.
                }
            });
    }

    /**
     * The guest is on the node Convoy has recorded. Whatever move a flag
     * described is over, so a move flag clears; a flag about the network on
     * the node it landed on clears once that network holds up.
     */
    private function recheckInPlace(Server $server): void
    {
        match ($server->flag_reason) {
            ServerFlagReason::DUPLICATE_VMID,
            ServerFlagReason::UNREGISTERED_NODE => $server->clearFlag(),
            // The guest that isn't this server's was on the other node, and this one is the
            // recorded node's. Whether it is the server's own takes a look at its config.
            ServerFlagReason::IDENTITY_MISMATCH => $server->raiseFlag(ServerFlagReason::IDENTITY_MISMATCH, [
                'vmid' => $server->vmid,
                'node' => $server->node->name,
            ]),
            ServerFlagReason::MISSING_BRIDGE,
            ServerFlagReason::UNREACHABLE_ADDRESSES => $this->recheckNetwork($server),
            // About the node the guest left, so the poll of that node checks it.
            ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED,
            // Not about where the guest is. Applying its settings clears it.
            ServerFlagReason::RESTORE_INCOMPLETE,
            // {@see settleMissingGuests()}, which runs for every node.
            ServerFlagReason::GUEST_MISSING,
            null => null,
        };
    }

    /**
     * Re-run the network half of a re-home. A link cleared for want of a
     * bridge is restored by name once the node has one, which is the same
     * resolution {@see rehome()} would have made had the bridge been there.
     */
    private function recheckNetwork(Server $server): void
    {
        $interface = $server->networkInterface;
        $bridge = $interface->name ?? $server->flag_properties['bridge'] ?? null;

        if ($interface === null && $bridge !== null) {
            $interface = $this->interfaceNamed($server->node, $bridge);

            if ($interface !== null) {
                $server->forceFill(['network_interface_id' => $interface->id])->save();
                $server->setRelation('networkInterface', $interface);
            }
        }

        $this->settleNetwork($server, $server->node, $bridge, $interface);
    }

    /**
     * Point the row at where the guest actually is. The interface link moves
     * with it by bridge name -- or is cleared and the server flagged when the
     * target has no such bridge, because a network sync through a bridge the
     * node doesn't have is how a survived failover turns into an outage.
     *
     * A bridge of the right name is necessary and not sufficient. `vmbr0`
     * exists on nearly every node and nothing makes two of them the same
     * network as far as Convoy is concerned: reachability is the pool-to-bridge
     * pivot, and a name match against a bridge carrying a different pool leaves
     * the server holding addresses its new node cannot route, which
     * ServerNetworkService then bakes into a fresh cloud-init drive. So the
     * address invariant is re-checked here against the matched bridge, and a
     * mismatch flags rather than resolving the anomaly.
     */
    private function rehome(Server $server, Node $target): void
    {
        $previous = $server->node;
        $before = clone $server;
        $bridge = $server->networkInterface?->name;
        $interface = $bridge === null ? null : $this->interfaceNamed($target, $bridge);

        $this->connection->transaction(function () use ($server, $target, $previous, $interface) {
            $server->forceFill([
                'node_id' => $target->id,
                'network_interface_id' => $interface?->id,
            ])->save();

            $this->audit->record(
                AuditEvent::ADMIN_SERVER_REHOMED,
                $server,
                ['from' => $previous->name, 'to' => $target->name, 'vmid' => $server->vmid],
                SystemActor::instance(),
            );
        });

        $server->setRelation('node', $target);
        $server->setRelation('networkInterface', $interface);

        $this->changes->record($server, [], $this->forwards->follow($server, $before));

        // Policies apply by node, so the ones it had may not cover it here.
        if (FirewallPolicy::query()->exists()) {
            SyncServerFirewallPoliciesJob::dispatch($server->id);
        }

        $this->settleNetwork($server, $target, $bridge, $interface);
    }

    /**
     * Flag the server when its network does not hold up on `$node`, and clear
     * a standing placement flag when it does. A clean re-home resolves
     * whatever placement anomaly was flagged before it (e.g. the target node
     * has since been registered).
     */
    private function settleNetwork(Server $server, Node $node, ?string $bridge, ?NetworkInterface $interface): void
    {
        if ($bridge !== null && $interface === null) {
            $server->raiseFlag(ServerFlagReason::MISSING_BRIDGE, [
                'node' => $node->name,
                'bridge' => $bridge,
            ]);

            return;
        }

        $stranded = $interface === null
            ? new Collection
            : $this->reachability->unreachableGroupsFor($server, $interface);

        if ($stranded->isNotEmpty()) {
            $server->raiseFlag(ServerFlagReason::UNREACHABLE_ADDRESSES, [
                'node' => $node->name,
                'bridge' => $interface->name,
                'pools' => $stranded->map(fn (AddressBlockGroup $group) => $group->name)->values()->all(),
            ]);

            return;
        }

        // A copy left on a migration's source node is another node's
        // question, so a clean re-home doesn't settle it. A VM that was
        // missing has turned up here.
        if ($server->placementInDoubt() || $server->flag_reason === ServerFlagReason::GUEST_MISSING) {
            $server->clearFlag();
        }
    }

    private function interfaceNamed(Node $node, string $bridge): ?NetworkInterface
    {
        return NetworkInterface::query()
            ->where('node_id', $node->id)
            ->where('name', $bridge)
            ->first();
    }
}
