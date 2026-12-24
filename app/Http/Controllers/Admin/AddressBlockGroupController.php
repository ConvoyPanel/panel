<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ipam\GenerateAddressesAction;
use App\Data\Ipam\AddressBlockGroupData;
use App\Data\Ipam\AddressCapacityData;
use App\Data\Ipam\IpamSummaryData;
use App\Data\Ipam\NearlyFullBlockData;
use App\Data\Node\NetworkInterfaceData;
use App\Data\PaginationMeta;
use App\Data\Server\ServerData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\AddressBlockGroups\AddressBlockGroupRequest;
use App\Http\Requests\Admin\AddressBlockGroups\AttachNodeRequest;
use App\Http\Requests\Admin\AddressBlockGroups\DetachNodeRequest;
use App\Http\Requests\Admin\AddressBlockGroups\StoreAddressBlockGroupRequest;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Filters\FiltersAddressBlockGroupWildcard;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersServerWildcard;
use App\Models\Filters\SearchTerm;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\Sorts\SortsAddressBlockGroupsByUse;
use App\Models\Sorts\SortsByExpression;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Throwable;

class AddressBlockGroupController
{
    public function __construct(
        private ConnectionInterface $connection,
        private GenerateAddressesAction $generateAddresses,
    ) {}

    public function index(Request $request)
    {
        $groups = QueryBuilder::for(AddressBlockGroup::query())
            ->withCount('addressBlocks', 'nodes')
            ->withAddressStateCounts(denseOnly: true)
            // The pool's total size is the sum of its blocks' geometry, so the rows come along
            // rather than costing a query per pool to add them up.
            ->with('addressBlocks:id,address_block_group_id,base_ip,prefix_length_from,prefix_length_to')
            ->with('natNetwork.node')
            ->defaultSort('-id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'address_block_groups.name'),
                SortsByExpression::named('addressBlocksCount', 'address_blocks_count'),
                SortsByExpression::named('nodesCount', 'nodes_count'),
                AllowedSort::custom('inUse', new SortsAddressBlockGroupsByUse),
            ])
            ->allowedFilters(
                AllowedFilter::custom(
                    '*', new FiltersAddressBlockGroupWildcard,
                ),
                // Pools attached to one of the node's interfaces.
                AllowedFilter::custom('node_id', FiltersExactTyped::bigint(), 'networkInterfaces.node_id'),
                'name',
                'description',
            )
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($groups, AddressBlockGroupData::class);
    }

    /**
     * The IPAM index's headline figures, across every pool.
     *
     * Deliberately not derived from the page of pools the table is showing: the moment there is a
     * second page, a total that quietly means "of the rows you can see" is wrong, and a wrong
     * headline is worse than none. One pass over the blocks (there are tens, not millions) carries
     * both the roll-up and the "which block is about to fill up" answer the tile needs.
     */
    public function summary()
    {
        $blocks = AddressBlock::query()->withAddressStateCounts()->get();

        $generated = $assigned = $reserved = $system = $available = 0;
        $totalUnits = 0;
        $denseBlocks = 0;
        $sparseBlocks = 0;
        $nearlyFull = [];

        foreach ($blocks as $block) {
            $capacity = AddressCapacityData::forBlock($block);

            // A sparse block contributes neither a denominator nor a numerator: counting its
            // minted addresses against the sized blocks' total would read past 100% full.
            if ($capacity->totalUnits === null) {
                $sparseBlocks++;

                continue;
            }

            $denseBlocks++;
            $generated += $capacity->generatedCount;
            $assigned += $capacity->assignedCount;
            $reserved += $capacity->reservedCount;
            $system += $capacity->systemCount;
            $available += $capacity->availableCount;

            $totalUnits += $capacity->totalUnits;

            // A block with nothing generated has no ratio, so it cannot be "nearly full" — it is
            // not set up yet, which is a different problem and a different message.
            $usable = $capacity->totalUnits - $capacity->systemCount;

            if ($capacity->generatedCount < 1 || $usable < 1) {
                continue;
            }

            $percent = (($capacity->assignedCount + $capacity->reservedCount) / $usable) * 100;

            if ($percent >= 90) {
                $nearlyFull[] = new NearlyFullBlockData(
                    id: $block->id,
                    addressBlockGroupId: $block->address_block_group_id,
                    label: $block->base_ip.'/'.$block->prefix_length_from,
                    percent: round($percent, 1),
                );
            }
        }

        usort($nearlyFull, fn (NearlyFullBlockData $a, NearlyFullBlockData $b) => $b->percent <=> $a->percent);

        return new IpamSummaryData(
            capacity: new AddressCapacityData(
                totalUnits: $denseBlocks > 0 ? $totalUnits : null,
                isSparse: $denseBlocks === 0 && $sparseBlocks > 0,
                generatedCount: $generated,
                assignedCount: $assigned,
                reservedCount: $reserved,
                systemCount: $system,
                availableCount: $available,
                sparseBlockCount: $sparseBlocks,
            ),
            poolsCount: AddressBlockGroup::query()->count(),
            blocksCount: $blocks->count(),
            nodesCount: NetworkInterface::query()
                ->whereHas('addressBlockGroups')
                ->distinct()
                ->count('node_id'),
            blocksNearlyFull: count($nearlyFull),
            fullestBlock: $nearlyFull[0] ?? null,
        );
    }

    public function show(AddressBlockGroup $addressBlockGroup)
    {
        $this->loadForShow($addressBlockGroup);

        return AddressBlockGroupData::from($addressBlockGroup);
    }

    private function loadForShow(AddressBlockGroup $pool): void
    {
        $pool->loadCount('addressBlocks', 'nodes');
        $pool->loadCount(AddressBlockGroup::addressStateCounts(denseOnly: true));
        $pool->load('addressBlocks:id,address_block_group_id,base_ip,prefix_length_from,prefix_length_to');
    }

    /**
     * The pool, and in the same request its first block and the bridge that uses it.
     *
     * @throws Throwable
     */
    public function store(StoreAddressBlockGroupRequest $request)
    {
        $attributes = $request->block();
        $interfaceId = $request->filled('network_interface_id') ? $request->integer('network_interface_id') : null;

        [$addressBlockGroup, $block] = $this->connection->transaction(function () use ($request, $attributes, $interfaceId) {
            $pool = AddressBlockGroup::create($request->pool());
            $block = $attributes === null ? null : $pool->addressBlocks()->create($attributes);

            if ($block !== null) {
                $this->generateAddresses->execute($block);
            }

            if ($interfaceId !== null) {
                $pool->networkInterfaces()->attach($interfaceId, ['vlan_tag' => $request->poolVlanTag()]);
            }

            return [$pool, $block];
        });

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_CREATED,
            subject: $addressBlockGroup,
            properties: ['name' => $addressBlockGroup->name],
        );

        if ($block !== null) {
            Audit::record(
                AuditEvent::ADMIN_ADDRESS_BLOCK_CREATED,
                subject: $block,
                properties: ['base_ip' => $block->base_ip, 'group' => $addressBlockGroup->name],
            );
        }

        if ($interfaceId !== null) {
            $this->recordAttached($addressBlockGroup, $interfaceId, $request->poolVlanTag());
        }

        $this->loadForShow($addressBlockGroup);

        return AddressBlockGroupData::from($addressBlockGroup);
    }

    public function update(AddressBlockGroupRequest $request, AddressBlockGroup $addressBlockGroup)
    {
        $addressBlockGroup->update($request->validated());

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_UPDATED,
            subject: $addressBlockGroup,
            properties: [
                'name' => $addressBlockGroup->name,
                'changed' => $addressBlockGroup->getChangedAttributeNames(),
            ],
        );

        return AddressBlockGroupData::from($addressBlockGroup);
    }

    public function destroy(AddressBlockGroup $addressBlockGroup): Response
    {
        Gate::authorize('delete', $addressBlockGroup);

        $addressBlockGroup->refuseIfNatPool('address_block_group', __('Delete the NAT network to remove it.'));

        $name = $addressBlockGroup->name;

        $addressBlockGroup->delete();

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_DELETED,
            subject: $addressBlockGroup,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }

    public function getAttachedNodes(Request $request, AddressBlockGroup $addressBlockGroup)
    {
        $interfaces = QueryBuilder::for($addressBlockGroup->networkInterfaces())
            ->with([
                'node' => fn ($query) => $query->forList(),
                'vlans',
                'addressBlockGroups.addressBlocks',
            ])
            ->select('network_interfaces.*')
            // One with no bridge on record counts for each bridge of its node.
            ->selectSub(
                Server::query()
                    ->selectRaw('count(*)')
                    ->where(fn (Builder $query) => $query
                        ->whereColumn('servers.network_interface_id', 'network_interfaces.id')
                        ->orWhere(fn (Builder $query) => $query
                            ->whereNull('servers.network_interface_id')
                            ->whereColumn('servers.node_id', 'network_interfaces.node_id')))
                    ->whereHas('addresses.addressBlock', fn (Builder $query) => $query
                        ->where('address_block_group_id', $addressBlockGroup->id)),
                'pool_servers_count',
            )
            ->defaultSort('-id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('node', '(select display_name from nodes where nodes.id = network_interfaces.node_id)'),
                SortsByExpression::text('fqdn', '(select fqdn from nodes where nodes.id = network_interfaces.node_id)'),
                SortsByExpression::text('name', 'network_interfaces.name'),
            ])
            ->allowedFilters([
                // Grouped, or the orWhereHas would escape the group's own constraint and
                // list interfaces attached to other groups.
                AllowedFilter::callback('*', function (Builder $query, $value) {
                    $value = SearchTerm::from($value);

                    $query->where(function (Builder $query) use ($value) {
                        $query->whereLike('name', "%{$value}%")
                            ->orWhereHas('node', function (Builder $query) use ($value) {
                                $query->whereLike('fqdn', "%{$value}%")
                                    ->orWhereLike('display_name', "%{$value}%");
                            });
                    });
                }),
                AllowedFilter::custom('node_id', FiltersExactTyped::bigint()),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        /** @var list<NetworkInterface> $rows */
        $rows = $interfaces->items();
        NetworkInterface::loadVlanUsage($rows);

        return PaginationMeta::paginate($interfaces, NetworkInterfaceData::class);
    }

    public function attachNode(AttachNodeRequest $request, AddressBlockGroup $addressBlockGroup)
    {
        $vlanTag = $request->poolVlanTag();

        // Attaching again sets the VLAN on the attachment there is.
        $addressBlockGroup->networkInterfaces()->syncWithoutDetaching([
            $request->integer('network_interface_id') => ['vlan_tag' => $vlanTag],
        ]);

        $this->recordAttached($addressBlockGroup, $request->integer('network_interface_id'), $vlanTag);

        return response()->json([], 201);
    }

    private function recordAttached(AddressBlockGroup $pool, int $interfaceId, ?int $vlanTag): void
    {
        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_NODE_ATTACHED,
            subject: $pool,
            properties: [
                'network_interface_id' => $interfaceId,
                ...($vlanTag !== null ? ['vlan_tag' => $vlanTag] : []),
            ],
        );
    }

    public function detachNode(DetachNodeRequest $request, AddressBlockGroup $addressBlockGroup, Node $node): Response
    {
        // One bridge when the request names it, otherwise every bridge on the node.
        $one = $request->has('network_interface_id');
        $interfaces = $node->networkInterfaces()
            ->when($one, fn ($query) => $query->whereKey($request->integer('network_interface_id')))
            ->get(['id', 'name']);
        $addressBlockGroup->networkInterfaces()->detach($interfaces->pluck('id'));

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_GROUP_NODE_DETACHED,
            subject: $addressBlockGroup,
            properties: [
                'node' => $node->name,
                ...($one ? ['interface' => $interfaces->first()?->name] : []),
            ],
        );

        return response()->noContent();
    }

    public function getCompatibleServers(Request $request, AddressBlockGroup $addressBlockGroup)
    {
        $servers = QueryBuilder::for(Server::query())
            ->with(['node' => fn ($query) => $query->forList()])
            ->whereHas('node.networkInterfaces.addressBlockGroups', function (Builder $query) use ($addressBlockGroup): void {
                $query->where('address_block_groups.id', $addressBlockGroup->id);
            })
            ->defaultSort('-id')
            ->allowedFilters([
                AllowedFilter::custom('*', new FiltersServerWildcard),
                AllowedFilter::custom('node_id', FiltersExactTyped::bigint()),
                AllowedFilter::custom('user_id', FiltersExactTyped::bigint()),
                'name',
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($servers, ServerData::class);
    }
}
