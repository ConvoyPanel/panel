<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ClusterResourceSnapshot;
use App\Data\Cluster\NodeResourceData;
use App\Data\Cluster\ServerResourceData;
use App\Data\Cluster\StorageResourceData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProxmoxLock;
use App\Events\Node\NodeCameBack;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Facades\Audit;
use App\Models\Node;
use App\Models\Server;
use App\Models\SystemActor;
use App\Services\Anchor\AnchorIdentityService;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\SuspensionEnforcer;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records whether Convoy can currently reach a node.
 *
 * Called from the scheduler rather than from a request: reading live state per
 * page render costs one PVE call per row, and an unreachable node burns the
 * full connect timeout rather than failing fast, so a listing would pay
 * `timeout x rows`. The read path only ever reads what this has written.
 *
 * The check is the authenticated API call, not an ICMP ping (which #104
 * proposed). A ping proves a NIC answered; it does not prove Proxmox is up, the
 * token is still valid, or the certificate is trusted. A host that pings while
 * answering `token_invalid` is down as far as Convoy is concerned.
 *
 * The call is `/cluster/resources`, which answers both questions Convoy has
 * about a node in one response: can we reach it, and what is each of its guests
 * doing. That is why it is this endpoint rather than `/nodes/{node}/status` --
 * the guest states come free, and a second endpoint would mean a second timeout
 * to sit through on a node that is down.
 *
 * It is not enough on its own: pveproxy answers it by itself, and every call
 * that changes a server goes on to pvedaemon. When a storage that hangs has
 * taken all of pvedaemon's workers, only `/cluster/status`, which the poll
 * reads next, shows it.
 *
 * See docs/node-status-plan.md.
 */
class NodeStatusPollService
{
    /** Polls in a row that find a node gone before it counts as gone: one can be a slow answer. */
    private const FAILURES_TO_REPORT = 2;

    public function __construct(
        private ProxmoxResourceClient $client,
        private ClusterIdentityService $clusterIdentity,
        private ServerPlacementService $serverPlacement,
        private GuestStateCache $guestStates,
        private NodeResourceSnapshotCache $resourceSnapshots,
        private StorageDiscoveryService $storageDiscovery,
        private StorageLinkSyncService $storageLinkSync,
        private SuspensionEnforcer $suspensions,
        private BridgeSyncService $bridges,
        private NodeReachability $reachability,
        private UnmanagedGuestService $unmanagedGuests,
        private NodeCertificateTrust $certificates,
        private MissedStartService $missedStarts,
        private NodeComparisonService $comparison,
        private ProxmoxServerClient $servers,
        private AnchorIdentityService $identity,
    ) {}

    public function handle(Node $node): NodeStatus
    {
        // The poll is what finds out that a node is back, so it always asks.
        return $this->reachability->probe(fn (): NodeStatus => $this->poll($node));
    }

    private function poll(Node $node): NodeStatus
    {
        try {
            $resources = $this->resourcesFrom($node);
        } catch (ConvoyRequestException|GuzzleRequestException|ConnectionException $e) {
            // The guest map is deliberately left to expire on its own rather
            // than being forgotten here. Until it lapses it is still the last
            // thing we actually observed, and a single failed poll is not
            // evidence that anything changed state.
            return $this->markUnreachable($node, $e, ConnectionErrorCode::fromException($e));
        }

        $this->guestStates->put($node, $this->mapGuestStates($node, $resources->servers));

        $storages = $this->storagesFor($node, $resources->storages);

        $resource = $this->findNodeResource($node, $resources);
        if ($resource !== null) {
            $this->resourceSnapshots->put($node, $resource, $storages);
        }

        // Which scope this node is in, resolved (and, when the host says it
        // moved, re-homed) before anything storage-shaped is written: both
        // steps below read the node's scope back out of the database.
        try {
            $cluster = $this->clusterIdentity->resolve($node, $storages);
        } catch (ConnectionException $e) {
            return $this->markUnreachable($node, $e, ConnectionErrorCode::PROXMOX_UNREACHABLE);
        }

        // Each guest row names the node it is actually on right now -- the
        // authoritative answer after an HA recovery or migration, which no
        // task log reliably records. Reconcile `servers.node_id` against it
        // while the snapshot is in hand.
        $this->serverPlacement->reconcile($cluster, $resources->servers);
        $this->serverPlacement->settleMigrationSources($node, $resources->servers);
        $this->serverPlacement->recheckIdentities($node);
        $this->serverPlacement->settleMissingGuests($node, $cluster, $resources->servers);

        // After the placement too: a server that followed its VM here is no longer without one.
        $this->unmanagedGuests->record($node, $cluster, $resources->servers);

        $this->comparison->polled($node);

        // After the placement is settled, so it stops the suspended server's own guest.
        $this->suspensions->handle($node, $resources->servers);

        $this->missedStarts->handle($node, $resource, $resources->servers);

        // What PVE says about the storages Convoy has registered, recorded next
        // to what the operator declared so the two can be compared.
        $this->storageDiscovery->handle($node, $storages);

        $status = $this->markOnline($node);

        // The response describes the whole cluster's storage layout, not just
        // this node's, so one poll is enough to keep every link matched to
        // where Proxmox says each pool is actually available.
        $this->storageLinkSync->handle($node, $cluster, $resources);

        $this->bridges->checkNatNetworks($node);

        return $status;
    }

    /**
     * A node that was enrolled again checks in with its new secret, which is
     * when the panel starts to use it. One whose heartbeats don't get through
     * refuses the old secret and never says so, so the new one is tried here.
     */
    private function resourcesFrom(Node $node): ClusterResourceSnapshot
    {
        try {
            return $this->client->setNode($node)->getResourceSnapshot();
        } catch (ConvoyRequestException $refused) {
            $pending = $node->anchorPendingSecret();

            if ($pending === null || $refused->response->status() !== 401 || ! $refused->isAgentFailure()) {
                throw $refused;
            }

            try {
                $resources = $this->client
                    ->setNode((clone $node)->forceFill(['agent_secret' => $pending]))
                    ->getResourceSnapshot();
            } catch (ConvoyRequestException|GuzzleRequestException|ConnectionException) {
                throw $refused;
            }

            $this->identity->checkedIn($node, $pending);
            $node->refresh();
            $this->client->setNode($node);

            return $resources;
        }
    }

    /**
     * This node's datastores, from the response we already have.
     *
     * Same cluster trap as the guest map: `/cluster/resources` answers for every
     * member, and a shared store is reported once per node that mounts it. Without
     * the filter one host's datastores would be attributed to another.
     *
     * @param  Collection<int, StorageResourceData>  $storages
     * @return Collection<int, StorageResourceData>
     */
    private function storagesFor(Node $node, Collection $storages): Collection
    {
        return $storages
            ->filter(fn (StorageResourceData $storage): bool => $storage->nodeName === $node->name)
            ->values();
    }

    private function findNodeResource(Node $node, ClusterResourceSnapshot $resources): ?NodeResourceData
    {
        return $resources->nodes->first(
            fn (NodeResourceData $resource): bool => $resource->nodeName === $node->name,
        );
    }

    /**
     * @param  Collection<int, ServerResourceData>  $guests
     * @return array<int, string> vmid => PVE status string
     */
    private function mapGuestStates(Node $node, Collection $guests): array
    {
        // On a real cluster this endpoint answers for every member, not
        // just the host we asked. Without this filter another node's guests
        // would be recorded against this one -- and vmids are only unique
        // per cluster, so the collision is silent.
        $guests = $guests->filter(fn (ServerResourceData $guest): bool => $guest->nodeName === $node->name);

        return $this->pausedForBackup($node, $guests) + $guests
            ->mapWithKeys(fn (ServerResourceData $guest): array => [$guest->vmid => $guest->status])
            ->all();
    }

    /**
     * A backup of a stopped guest starts it paused, and this endpoint calls that
     * running. A guest that a backup has locked and that wasn't known to run is
     * asked for itself. Backups run one after another, so that is one at most.
     *
     * @param  Collection<int, ServerResourceData>  $guests
     * @return array<int, string>
     */
    private function pausedForBackup(Node $node, Collection $guests): array
    {
        $vmids = $guests
            ->filter(fn (ServerResourceData $guest): bool => $guest->lockStatus === ProxmoxLock::BACKUP
                && $guest->status === PowerState::RUNNING->value)
            ->pluck('vmid');

        if ($vmids->isEmpty()) {
            return [];
        }

        return $node->servers()
            ->whereIn('vmid', $vmids)
            ->get()
            ->reject(fn (Server $server): bool => $this->guestStates->stateFor($server) === PowerState::RUNNING)
            ->mapWithKeys(function (Server $server) {
                try {
                    return [$server->vmid => $this->servers->setServer($server)->getState()->powerState->value];
                } catch (ConvoyRequestException|ConnectionException) {
                    return [];
                }
            })
            ->all();
    }

    private function markOnline(Node $node): NodeStatus
    {
        $wasUnreachable = $node->status === NodeStatus::UNREACHABLE;
        $wasReported = $wasUnreachable && $node->consecutive_failures >= self::FAILURES_TO_REPORT;

        $node->forceFill([
            'status' => NodeStatus::ONLINE,
            'status_code' => null,
            'status_message' => null,
            'last_seen_at' => now(),
            'status_checked_at' => now(),
            'consecutive_failures' => 0,
        ])->save();

        $this->reachability->markUp($node);

        if ($wasUnreachable) {
            Log::info("Node {$node->name} is answering again.");

            NodeCameBack::dispatch($node);
        }

        if ($wasReported) {
            Audit::record(
                AuditEvent::ADMIN_NODE_RECOVERED,
                subject: $node,
                properties: ['name' => $node->display_name],
                actor: SystemActor::instance(),
            );
        }

        return NodeStatus::ONLINE;
    }

    private function markUnreachable(Node $node, Throwable $exception, ConnectionErrorCode $code): NodeStatus
    {
        $wasUnreachable = $node->status === NodeStatus::UNREACHABLE;
        $message = $exception->getMessage();

        if ($code === ConnectionErrorCode::CERTIFICATE_EXPIRED && ($expiry = $this->certificates->expiry($node)) !== null) {
            $message = "The node's certificate expired on {$expiry->toFormattedDateString()}.";
        }

        $node->forceFill([
            'status' => NodeStatus::UNREACHABLE,
            // Classified through the same vocabulary the connection test and
            // NodeUnreachableException use, so "why is this node unhappy" reads
            // identically wherever it surfaces.
            'status_code' => $code,
            'status_message' => $message,
            'status_checked_at' => now(),
            // last_seen_at deliberately untouched: it records the last time the
            // node actually answered, which is what staleness is measured from.
            'consecutive_failures' => $node->consecutive_failures + 1,
        ])->save();

        // Once, not for every poll and every job that finds it gone.
        if (! $wasUnreachable) {
            Log::warning("Node {$node->name} is unreachable: {$message}");
        }

        if ($node->consecutive_failures === self::FAILURES_TO_REPORT) {
            Audit::record(AuditEvent::ADMIN_NODE_UNREACHABLE, subject: $node, properties: [
                'name' => $node->display_name,
                'code' => $code->value,
                'message' => $message,
            ], actor: SystemActor::instance());
        }

        // A connection that was made and never answered isn't counted by the
        // calls themselves. Two polls in a row is more than one slow answer.
        // One that failed is, and there the next call that gets through ends it.
        if ($exception instanceof ConnectionException
            && ! $exception instanceof AgentUnavailableException
            && ! NodeReachability::isFailedConnection($exception)
            && $node->consecutive_failures >= NodeReachability::FAILED_CONNECTIONS) {
            $this->reachability->markDown($node, $code, $message);
        }

        return NodeStatus::UNREACHABLE;
    }
}
