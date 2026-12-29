<?php

namespace App\Services\Nodes;

use App\Data\Admin\NodeChanges\ComparedGuestData;
use App\Data\Admin\NodeChanges\ComparedServerData;
use App\Data\Admin\NodeChanges\NodeComparisonData;
use App\Data\Admin\NodeChanges\UncheckedNodeData;
use App\Data\Server\GuestLocationData;
use App\Enums\Node\NodeChangeKind;
use App\Enums\Node\NodeStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Node\CompareNodeGuestsJob;
use App\Models\Deployment;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\UnmanagedGuest;
use App\Services\Backups\RestoreFromBackupService;
use App\Support\Jobs\JobQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\LaravelData\DataCollection;

/**
 * How the servers in Convoy differ from the VMs on the nodes, for an admin who has restored a backup
 * of the panel.
 *
 * It's put together from what the status polls record, so nothing is asked of a node here. The one
 * thing a poll doesn't look at is whether the VM at a server's VMID is still that server's, and
 * {@see CompareNodeGuestsJob} does that once per node.
 */
class NodeComparisonService
{
    private const QUEUED = 'queued';

    private const DONE = 'done';

    public function __construct(
        private NodeChangePause $pause,
        private GuestStateCache $guestStates,
        private RestoreFromBackupService $restores,
        private LostGuestService $lostGuests,
    ) {}

    /** After a poll the node answered: compare its VMs, unless that's been done since the restore. */
    public function polled(Node $node): void
    {
        if ($this->pause->isActive() && Cache::add($this->key($node), self::QUEUED, now()->addMinutes(10))) {
            CompareNodeGuestsJob::dispatch($node->id)->onQueue(JobQueue::SYNC);
        }
    }

    public function markCompared(Node $node): void
    {
        Cache::put($this->key($node), self::DONE, now()->addMonth());
    }

    /** The node stopped answering halfway, so the next poll starts again. */
    public function forgetComparison(Node $node): void
    {
        Cache::forget($this->key($node));
    }

    public function compare(): NodeComparisonData
    {
        $nodes = Node::query()->orderBy('display_name')->get()->keyBy('id');

        return new NodeComparisonData(
            uncheckedNodes: UncheckedNodeData::collect($this->uncheckedNodes($nodes), DataCollection::class),
            missing: ComparedServerData::collect($this->missing(), DataCollection::class),
            unmanaged: ComparedGuestData::collect($this->unmanaged($nodes), DataCollection::class),
            changing: ComparedServerData::collect($this->changing(), DataCollection::class),
        );
    }

    /**
     * @param  Collection<int, Node>  $nodes
     * @return list<UncheckedNodeData>
     */
    private function uncheckedNodes(Collection $nodes): array
    {
        return $nodes
            ->reject(fn (Node $node): bool => Cache::get($this->key($node)) === self::DONE)
            ->map(fn (Node $node): UncheckedNodeData => new UncheckedNodeData(
                id: $node->id,
                displayName: $node->display_name,
                isUnreachable: $node->currentStatus() === NodeStatus::UNREACHABLE,
            ))
            ->values()
            ->all();
    }

    /** @return list<ComparedServerData> */
    private function missing(): array
    {
        $servers = Server::query()
            ->whereIn('flag_reason', [ServerFlagReason::GUEST_MISSING, ServerFlagReason::IDENTITY_MISMATCH])
            ->with(['node', 'user'])
            ->orderBy('name')
            ->get();
        $locations = $this->lostGuests->locate($servers);

        return $servers->map(fn (Server $server): ComparedServerData => $this->describe($server, locations: $locations->get($server->id, [])))->all();
    }

    /**
     * @param  Collection<int, Node>  $nodes
     * @return list<ComparedGuestData>
     */
    private function unmanaged(Collection $nodes): array
    {
        // The copy a move is making is listed with its server, if it's needed at all.
        $copies = ServerMigrationTransfer::query()->unfinished()->get()
            ->map(fn (ServerMigrationTransfer $transfer): string => "{$transfer->destination_node_id}:{$transfer->destination_vmid}")
            ->flip();

        return UnmanagedGuest::query()
            ->withoutServer()
            ->orderBy('vmid')
            ->get()
            ->reject(fn (UnmanagedGuest $guest) => $copies->has("{$guest->node_id}:{$guest->vmid}"))
            ->map(fn (UnmanagedGuest $guest): ComparedGuestData => new ComparedGuestData(
                nodeId: $guest->node_id,
                nodeName: $nodes[$guest->node_id]->display_name,
                vmid: $guest->vmid,
                name: $guest->name,
                state: PowerState::tryFrom($this->guestStates->forNodeId($guest->node_id)[$guest->vmid] ?? ''),
            ))
            ->sortBy([['nodeName', 'asc'], ['vmid', 'asc']])
            ->values()
            ->all();
    }

    /** @return list<ComparedServerData> */
    private function changing(): array
    {
        $suspended = Server::query()
            ->whereNotNull('suspended_at')
            ->with(['node', 'user'])
            ->get()
            ->filter(fn (Server $server): bool => $server->hasGuest()
                && $server->flag_reason !== ServerFlagReason::GUEST_MISSING
                && ! $server->placementInDoubt()
                && PowerState::tryFrom($this->guestStates->forNodeId($server->node_id)[$server->vmid] ?? '')?->isOn())
            ->map(fn (Server $server): ComparedServerData => $this->describe($server, NodeChangeKind::STOP));

        $migrating = Server::query()
            ->where('lifecycle', ServerLifecycle::MIGRATING)
            ->with(['node', 'user'])
            ->get();
        $locations = $this->lostGuests->locate($migrating);
        $migrating = $migrating->map(fn (Server $server): ComparedServerData => $this->describe(
            $server,
            $this->lostGuests->isPastUndoing($server)
                ? NodeChangeKind::FINISH_MIGRATION
                : NodeChangeKind::UNDO_MIGRATION,
            $locations->get($server->id, []),
        ));

        $restoring = Deployment::query()
            ->nonCompleted()
            ->where('type', DeploymentType::RESTORE)
            ->whereRelation('server', 'lifecycle', ServerLifecycle::RESTORING_BACKUP)
            ->with(['server.node', 'server.user'])
            ->get()
            ->reject($this->restores->isTooLate(...))
            ->map(fn (Deployment $deployment): ComparedServerData => $this->describe($deployment->server, NodeChangeKind::FINISH_RESTORE));

        return $suspended->concat($migrating)->concat($restoring)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** @param  list<GuestLocationData>  $locations */
    private function describe(Server $server, ?NodeChangeKind $change = null, array $locations = []): ComparedServerData
    {
        return new ComparedServerData(
            id: $server->id,
            uuid: $server->uuid,
            name: $server->name,
            ownerName: $server->user->name,
            nodeId: $server->node_id,
            nodeName: $server->node->display_name,
            vmid: $server->vmid,
            isReplaced: $server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH,
            change: $change,
            guestLocations: $locations,
        );
    }

    /** With the time of the restore, so another restore starts over. */
    private function key(Node $node): string
    {
        return "node:{$node->id}:compared-since-restore:{$this->pause->since()?->getTimestamp()}";
    }
}
