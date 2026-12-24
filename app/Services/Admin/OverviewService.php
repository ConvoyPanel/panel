<?php

namespace App\Services\Admin;

use App\Data\Admin\Overview\AddressUsageData;
use App\Data\Admin\Overview\BackupSummaryData;
use App\Data\Admin\Overview\FleetSummaryData;
use App\Data\Admin\Overview\FullStorageData;
use App\Data\Admin\Overview\ISOSummaryData;
use App\Data\Admin\Overview\LowAddressPoolData;
use App\Data\Admin\Overview\MetricTrendData;
use App\Data\Admin\Overview\NodeSummaryData;
use App\Data\Admin\Overview\OfflineStorageData;
use App\Data\Admin\Overview\OverviewData;
use App\Data\Admin\Overview\OverviewTrendsData;
use App\Data\Admin\Overview\RelaySummaryData;
use App\Data\Admin\Overview\ResourceAllocationData;
use App\Data\Admin\Overview\ServerBreakdownData;
use App\Data\Admin\Overview\ServerReferenceData;
use App\Data\Admin\Overview\UnappliedPolicyData;
use App\Data\Ipam\AddressCapacityData;
use App\Data\Server\Firewall\UnappliedNodeData;
use App\Enums\Node\NodeStatus;
use App\Enums\Node\Storage\StorageContentType;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\User\UserType;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\FirewallPolicySync;
use App\Models\ISO;
use App\Models\Node;
use App\Models\Relay;
use App\Models\Server;
use App\Models\Storage;
use App\Models\User;
use App\Models\Webhook;
use App\Services\Metrics\VictoriaMetrics;
use App\Services\Nodes\NodeResourceSnapshotCache;
use App\Support\SharedDisks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\LaravelData\DataCollection;

class OverviewService
{
    // Versioned with the shape of OverviewData, so a panel just upgraded doesn't read a cached
    // copy that lacks a property.
    private const CACHE_KEY = 'admin:overview:9';

    private const CACHE_SECONDS = 15;

    /** Where the storage lists turn their bar yellow. */
    private const FULL_STORAGE_PERCENT = 85;

    private const LOW_POOL_PERCENT = 10;

    public function __construct(
        private readonly VictoriaMetrics $metrics,
        private readonly NodeResourceSnapshotCache $resourceSnapshots,
    ) {}

    public function metrics(): OverviewData
    {
        /** @var OverviewData $data */
        $data = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());

        // The DataCollection context is not preserved across cache serialization; re-apply the
        // endpoint contract so cached responses keep `nodes` as an array instead of `{ data: [] }`.
        $data->nodes->withoutWrapping();
        $data->relays->withoutWrapping();
        $data->unappliedPolicies->withoutWrapping();
        $data->unappliedPolicies->each(fn (UnappliedPolicyData $policy) => $policy->nodes->withoutWrapping());
        $data->offlineStorages->withoutWrapping();
        $data->fullStorages->withoutWrapping();
        $data->lowAddressPools->withoutWrapping();

        return $data;
    }

    /**
     * Flattened scalar metrics recorded to the time-series store. Names are prefixed so a single
     * range query (`convoy_overview_.+`) fetches them all back for trends.
     *
     * @return array<string, int|float>
     */
    public function snapshotMetrics(): array
    {
        $m = $this->metrics();

        return [
            'convoy_overview_servers' => $m->summary->servers,
            'convoy_overview_nodes' => $m->summary->nodes,
            'convoy_overview_users' => $m->summary->users,
            'convoy_overview_failed_servers' => $m->summary->failedServers,
            'convoy_overview_memory_percent' => $m->memory->percent,
            'convoy_overview_storage_percent' => $m->storage->percent,
            'convoy_overview_addresses_assigned' => $m->addresses->assigned,
            'convoy_overview_backups_total' => $m->backups->total,
            'convoy_overview_backups_failed' => $m->backups->failed,
            'convoy_overview_isos_total' => $m->isos->total,
        ];
    }

    private function build(): OverviewData
    {
        $nodes = $this->loadNodes();
        $allocations = $this->loadServerAllocations();
        $lifecycles = $this->loadServerLifecycles();
        $suspended = $this->countSuspendedServers();

        return new OverviewData(
            generatedAt: CarbonImmutable::now(),
            summary: $this->summary($nodes, $lifecycles),
            servers: $this->servers($lifecycles, $suspended),
            memory: $this->memory($nodes, $allocations),
            storage: $this->storage($allocations),
            addresses: $this->addresses(),
            backups: $this->backups(),
            isos: $this->isos(),
            failingWebhooks: Webhook::query()->failing()->count(),
            nodes: NodeSummaryData::collect(
                $nodes->map(fn (Node $node) => $this->node($node, $allocations))->values(),
                DataCollection::class,
            )->withoutWrapping(),
            relays: RelaySummaryData::collect(
                Relay::query()->whereNotNull('enrolled_at')->orderBy('name')->get()
                    ->map(fn (Relay $relay) => new RelaySummaryData(
                        id: $relay->id,
                        name: $relay->name,
                        bundled: $relay->bundled,
                        panelTlsMode: $relay->panel_tls_mode,
                        panelKeyStatus: $relay->anchorPanelKeyStatus(),
                    ))->values(),
                DataCollection::class,
            )->withoutWrapping(),
            unappliedPolicies: $this->unappliedPolicies(),
            offlineStorages: $this->offlineStorages(),
            fullStorages: $this->fullStorages(),
            lowAddressPools: $this->lowAddressPools(),
            trends: $this->trends(),
        );
    }

    /** @return DataCollection<int, UnappliedPolicyData> */
    private function unappliedPolicies(): DataCollection
    {
        $policies = FirewallPolicySync::query()
            ->failed()
            ->with(['policy', 'node'])
            ->get()
            ->groupBy('firewall_policy_id')
            ->map(fn (Collection $syncs) => new UnappliedPolicyData(
                uuid: $syncs->first()->policy->uuid,
                name: $syncs->first()->policy->name,
                nodes: UnappliedNodeData::collect(
                    $syncs->map(fn (FirewallPolicySync $sync) => UnappliedNodeData::fromModel($sync))
                        ->sortBy('name')
                        ->values(),
                    DataCollection::class,
                )->withoutWrapping(),
            ))
            ->sortBy('name')
            ->values();

        return UnappliedPolicyData::collect($policies, DataCollection::class)->withoutWrapping();
    }

    private function trends(): OverviewTrendsData
    {
        // One range query over ~30 days (daily step) powers both the sparkline series and the delta.
        $series = $this->metrics->queryRange('{__name__=~"convoy_overview_.+"}', '-30d', 'now', '86400');

        return new OverviewTrendsData(
            servers: $this->trend($series, 'convoy_overview_servers'),
            nodes: $this->trend($series, 'convoy_overview_nodes'),
            users: $this->trend($series, 'convoy_overview_users'),
            backups: $this->trend($series, 'convoy_overview_backups_total'),
        );
    }

    /** @param  array<string, array<int, array{0: int, 1: float}>>  $series */
    private function trend(array $series, string $name): MetricTrendData
    {
        $points = $series[$name] ?? [];
        if ($points === []) {
            return new MetricTrendData(delta: null, series: []);
        }

        $values = array_map(fn (array $point): float => $point[1], $points);
        $current = end($values);

        // Delta vs. the sample nearest 7 days ago — but only once we hold ~a week of history, so a
        // fresh install shows no misleading delta.
        $delta = null;
        if ($points[0][0] <= now()->subDays(6)->getTimestamp()) {
            $target = now()->subDays(7)->getTimestamp();
            $nearest = $points[0][1];
            $bestDiff = PHP_INT_MAX;
            foreach ($points as [$timestamp, $value]) {
                $diff = abs($timestamp - $target);
                if ($diff < $bestDiff) {
                    $bestDiff = $diff;
                    $nearest = $value;
                }
            }
            $delta = round($current - $nearest, 2);
        }

        return new MetricTrendData(delta: $delta, series: array_values($values));
    }

    /** @return Collection<int, Node> */
    private function loadNodes(): Collection
    {
        return Node::query()
            ->select([
                'id', 'display_name', 'name', 'fqdn', 'memory', 'status', 'status_checked_at',
                'status_code', 'last_seen_at', 'cluster_id',
                'agent_uuid', 'agent_enrolled_at', 'agent_panel_key', 'agent_panel_tls_mode', 'has_quorum',
            ])
            ->with('cluster:id,firewall_enforced')
            ->withCount('servers')
            ->orderBy('display_name')
            ->get();
    }

    /**
     * Per-node allocated memory/disk, in bytes.
     *
     * @return Collection<int|string, \stdClass> keyed by node_id
     */
    private function loadServerAllocations(): Collection
    {
        return Server::query()
            ->toBase()
            ->select('node_id')
            ->selectRaw('COALESCE(SUM(memory), 0) as memory_allocated')
            ->selectRaw('COALESCE(SUM(disk), 0) as disk_allocated')
            ->groupBy('node_id')
            ->get()
            ->keyBy('node_id');
    }

    /** @return Collection<string, int>  lifecycle value => count */
    private function loadServerLifecycles(): Collection
    {
        return Server::query()
            ->toBase()
            ->select('lifecycle')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('lifecycle')
            ->get()
            ->mapWithKeys(fn (object $row) => [(string) $row->lifecycle => (int) $row->total]);
    }

    /**
     * Suspended servers, counted separately because suspension is not a lifecycle bucket.
     *
     * The ready count leaves these out. A suspended server in any other stage (installing,
     * failed, deleting) is still counted under that stage as well.
     */
    private function countSuspendedServers(): int
    {
        return Server::query()->whereNotNull('suspended_at')->count();
    }

    /** @param  Collection<int, Node>  $nodes */
    private function summary(Collection $nodes, Collection $lifecycles): FleetSummaryData
    {
        return new FleetSummaryData(
            servers: (int) $lifecycles->sum(),
            nodes: $nodes->count(),
            users: User::query()->where('type', '=', UserType::STANDARD)->count(),
            guests: User::query()->where('type', '=', UserType::GUEST)->count(),
            failedServers: $this->failedServers($lifecycles),
            flaggedClusters: Cluster::query()->whereNotNull('flagged_at')->count(),
        );
    }

    private function servers(Collection $lifecycles, int $suspended): ServerBreakdownData
    {
        return new ServerBreakdownData(
            total: (int) $lifecycles->sum(),
            // A suspended server is not ready for use, so it counts under Suspended alone.
            ready: Server::query()
                ->where('lifecycle', '=', ServerLifecycle::READY)
                ->whereNull('suspended_at')
                ->count(),
            waiting: (int) ($lifecycles[ServerLifecycle::DEFERRED_OS_SELECTION->value] ?? 0),
            installing: (int) ($lifecycles[ServerLifecycle::INSTALLING->value] ?? 0),
            restoring: (int) ($lifecycles[ServerLifecycle::RESTORING_BACKUP->value] ?? 0),
            migrating: (int) ($lifecycles[ServerLifecycle::MIGRATING->value] ?? 0),
            deleting: (int) ($lifecycles[ServerLifecycle::DELETING->value] ?? 0),
            failed: $this->failedServers($lifecycles),
            suspended: $suspended,
            flagged: Server::query()->whereNotNull('flagged_at')->count(),
            missingGuests: Server::query()->where('flag_reason', ServerFlagReason::GUEST_MISSING)->count(),
            onlyFailed: $this->only(Server::query()->whereIn('lifecycle', ServerLifecycle::failed())),
            onlyFlagged: $this->only(Server::query()->whereNotNull('flagged_at')),
            lifecycles: $lifecycles->all(),
        );
    }

    /**
     * The server a count of one is about, so the notice can name it and link to it.
     *
     * @param  Builder<Server>  $query
     */
    private function only(Builder $query): ?ServerReferenceData
    {
        $servers = $query->limit(2)->get(['id', 'uuid', 'name', 'lifecycle', 'flag_reason', 'flag_properties']);

        return $servers->count() === 1 ? ServerReferenceData::fromModel($servers->first()) : null;
    }

    private function failedServers(Collection $lifecycles): int
    {
        return (int) collect(ServerLifecycle::failed())
            ->sum(fn (ServerLifecycle $lifecycle) => $lifecycles[$lifecycle->value] ?? 0);
    }

    /** @param  Collection<int, Node>  $nodes */
    private function memory(Collection $nodes, Collection $allocations): ResourceAllocationData
    {
        $allocated = (int) $allocations->sum('memory_allocated');

        return $this->allocation($allocated, (int) $nodes->sum('memory'));
    }

    private function storage(Collection $allocations): ResourceAllocationData
    {
        $allocated = (int) $allocations->sum('disk_allocated');

        /*
         * Total VM-disk capacity: distinct storages that back VM disks and are
         * attached to a node (storage no node reaches is not usable fleet
         * capacity). Distinct by row, so a shared pool counts once however many
         * nodes mount it, and storages on one disk of a node count once too.
         *
         * Prefers what the poll observed over what the operator typed. `size` is
         * a hand-entered figure that nothing checks and everything else on the
         * storage now reads from discovery; leaving the one fleet-wide number on
         * the declared value would make the dashboard disagree with every page
         * beneath it. It remains the fallback for a storage no node has reported
         * yet, which is the only case where it is the best answer available.
         */
        [$local, $whole] = Storage::query()
            ->stores(StorageContentType::KVM)
            ->whereHas('nodes')
            ->with('nodes')
            ->get()
            ->partition(fn (Storage $storage) => ! $storage->is_pve_shared && $storage->recordedCapacity()['at'] !== null);

        $total = $whole->sum(fn (Storage $storage) => $storage->recordedCapacity()['total'] ?? $storage->size)
            + $local->flatMap(fn (Storage $storage) => $storage->nodes)
                ->filter(fn (Node $node) => $node->pivot->discovered_at !== null)
                ->groupBy('id')
                ->sum(fn (Collection $links) => SharedDisks::once($links->map(fn (Node $node) => [
                    'total' => (int) $node->pivot->discovered_total,
                    'used' => (int) $node->pivot->discovered_used,
                ]))->sum('total'));

        return $this->allocation($allocated, (int) $total);
    }

    /** @return DataCollection<int, OfflineStorageData> */
    private function offlineStorages(): DataCollection
    {
        // A node that is down can't say anything about its storages, and is a problem of its own.
        $isOffline = fn (Builder|BelongsToMany $nodes) => $nodes
            ->where('nodes.status', NodeStatus::ONLINE)
            ->whereNotNull('storage_to_node.offline_since');

        return OfflineStorageData::collect(
            Storage::query()
                ->whereHas('nodes', $isOffline)
                ->with(['nodes' => $isOffline])
                ->orderBy('name')
                ->get()
                ->map(fn (Storage $storage) => new OfflineStorageData(
                    id: $storage->id,
                    name: $storage->display_name ?? $storage->name,
                    nodes: $storage->nodes->map(fn (Node $node) => $node->display_name)->values()->all(),
                    servers: Server::query()
                        ->whereIn('node_id', $storage->nodes->modelKeys())
                        ->whereHas('disks', fn (Builder $disks) => $disks->where('storage_id', $storage->id))
                        ->count(),
                ))->all(),
            DataCollection::class,
        )->withoutWrapping();
    }

    /** @return DataCollection<int, FullStorageData> */
    private function fullStorages(): DataCollection
    {
        $storages = Storage::query()->with('nodes')->get()->flatMap(fn (Storage $storage) => $storage->is_pve_shared
            ? [$this->fullStorage($storage)]
            // The same name on another node is another disk.
            : $storage->nodes->map(fn (Node $node) => $this->fullStorage($storage, $node)));

        return FullStorageData::collect(
            $storages->filter()->sortByDesc('percent')->values()->all(),
            DataCollection::class,
        )->withoutWrapping();
    }

    private function fullStorage(Storage $storage, ?Node $node = null): ?FullStorageData
    {
        ['total' => $total, 'used' => $used, 'at' => $at] = $storage->recordedCapacity($node);

        if (! $total || ! Storage::isCurrent($at)) {
            return null;
        }

        $percent = $this->percentage((int) $used, $total);

        if ($percent < self::FULL_STORAGE_PERCENT) {
            return null;
        }

        $sums = Storage::query()->withUsageSums($node)->findOrFail($storage->id);

        return new FullStorageData(
            id: $storage->id,
            name: $storage->display_name ?? $storage->name,
            node: $node?->display_name,
            used: (int) $used,
            total: $total,
            percent: $percent,
            allocated: $sums->server_usage + $sums->backup_usage,
        );
    }

    /** @return DataCollection<int, LowAddressPoolData> */
    private function lowAddressPools(): DataCollection
    {
        $pools = AddressBlockGroup::query()
            ->withAddressStateCounts(denseOnly: true)
            ->with('addressBlocks:id,address_block_group_id,base_ip,prefix_length_from,prefix_length_to')
            ->orderBy('name')
            ->get()
            ->map(function (AddressBlockGroup $pool) {
                $capacity = AddressCapacityData::forGroup($pool);
                $total = $capacity->usable() ?? 0;

                return new LowAddressPoolData(
                    id: $pool->id,
                    name: $pool->name,
                    left: max($total - $capacity->inUse(), 0),
                    total: $total,
                );
            })
            ->filter(fn (LowAddressPoolData $pool) => $pool->total > 0
                && $pool->left * 100 < $pool->total * self::LOW_POOL_PERCENT)
            ->sortBy('left')
            ->values();

        return LowAddressPoolData::collect($pools, DataCollection::class)->withoutWrapping();
    }

    /** Counted as on the IPAM page. */
    private function addresses(): AddressUsageData
    {
        $capacity = AddressCapacityData::forBlocks(AddressBlock::query()->withAddressStateCounts()->get());
        $total = $capacity->usable() ?? 0;

        return new AddressUsageData(
            pools: AddressBlockGroup::query()->count(),
            total: $total,
            inUse: $capacity->inUse(),
            assigned: $capacity->assignedCount,
            available: $capacity->availableCount,
            percent: $this->percentage($capacity->inUse(), $total),
        );
    }

    private function backups(): BackupSummaryData
    {
        return new BackupSummaryData(
            total: Backup::query()->count(),
            successful: Backup::query()->successful()->count(),
            pending: Backup::query()->whereNull('completed_at')->count(),
            failed: Backup::query()->failed()->count(),
        );
    }

    private function isos(): ISOSummaryData
    {
        // A library entry is complete the moment it exists -- there is no
        // per-node download to be pending on any more, because residency is
        // settled when someone mounts it.
        $total = ISO::query()->count();

        return new ISOSummaryData(
            total: $total,
            successful: $total,
            pending: 0,
        );
    }

    private function node(Node $node, Collection $allocations): NodeSummaryData
    {
        $row = $allocations->get($node->id);
        $allocated = (int) ($row->memory_allocated ?? 0);

        return new NodeSummaryData(
            id: $node->id,
            displayName: $node->display_name,
            name: $node->name,
            fqdn: $node->fqdn,
            servers: (int) $node->servers_count,
            status: $node->currentStatus(),
            statusCode: $node->currentStatus() === NodeStatus::UNREACHABLE ? $node->status_code : null,
            lastSeenAt: $node->last_seen_at,
            memory: $this->allocation($allocated, (int) $node->memory),
            resources: $this->resourceSnapshots->for($node),
            firewallEnforced: $node->cluster?->firewall_enforced,
            panelTlsMode: $node->agent_panel_tls_mode,
            panelKeyStatus: $node->anchorPanelKeyStatus(),
            hasQuorum: $node->has_quorum,
        );
    }

    private function allocation(int $allocated, int $total): ResourceAllocationData
    {
        return new ResourceAllocationData(
            allocated: $allocated,
            total: $total,
            percent: $this->percentage($allocated, $total),
        );
    }

    private function percentage(int $value, int $total): float
    {
        if ($total <= 0) {
            return 0;
        }

        return round(($value / $total) * 100, 2);
    }
}
