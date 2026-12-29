<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Ipam\GenerateAddressesAction;
use App\Data\Ipam\AddressBlockData;
use App\Data\PaginationMeta;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressVersion;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\AddressBlocks\MoveAddressBlockRequest;
use App\Http\Requests\Admin\AddressBlocks\StoreAddressBlockRequest;
use App\Http\Requests\Admin\AddressBlocks\UpdateAddressBlockRequest;
use App\Jobs\Server\BatchSyncNetworkSettingsJob;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\Filters\FiltersAddressBlockWildcard;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Sorts\SortsAddressBlocks;
use App\Services\Addresses\AddressAllocationService;
use App\Support\Api\QueryBuilder;
use App\Support\IpAddress;
use App\Support\PerPage;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Throwable;

class AddressBlockController
{
    public function __construct(
        private ConnectionInterface $connection,
        private GenerateAddressesAction $generateAddresses,
        private AddressAllocationService $allocation,
    ) {}

    public function index(Request $request, AddressBlockGroup $addressBlockGroup)
    {
        $blocks = QueryBuilder::for($addressBlockGroup->addressBlocks())
            ->withAddressStateCounts()
            ->defaultSort('-id')
            // Named after the table's column ids, which is what it sends when a header is clicked.
            ->allowedSorts(
                'id',
                AllowedSort::custom('name', new SortsAddressBlocks),
                AllowedSort::custom('base_ip', new SortsAddressBlocks),
                AllowedSort::custom('units', new SortsAddressBlocks),
                AllowedSort::custom('in_use', new SortsAddressBlocks),
            )
            ->allowedFilters(
                AllowedFilter::custom('*', new FiltersAddressBlockWildcard),
                'name',
                'description',
                AllowedFilter::custom('version', FiltersExactTyped::enum(AddressVersion::class)),
                AllowedFilter::custom('base_ip', FiltersExactTyped::inet()),
                AllowedFilter::custom('gateway', FiltersExactTyped::inet()),
                AllowedFilter::custom('mac_address', FiltersExactTyped::macaddr()),
                AllowedFilter::custom('prefix_length_to', FiltersExactTyped::integer()),
                AllowedFilter::custom('prefix_length_from', FiltersExactTyped::integer()),
            )
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($blocks, AddressBlockData::class);
    }

    public function show(AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock)
    {
        $addressBlock->loadCount(AddressBlock::addressStateCounts());

        return AddressBlockData::from($addressBlock);
    }

    public function store(StoreAddressBlockRequest $request, AddressBlockGroup $addressBlockGroup)
    {
        /** @var AddressBlock $block */
        $block = $this->connection->transaction(function () use ($request, $addressBlockGroup) {
            $block = $addressBlockGroup->addressBlocks()->create($request->validated());
            $this->generateAddresses->execute($block);

            return $block;
        });

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_CREATED,
            subject: $block,
            properties: ['base_ip' => $block->base_ip, 'group' => $addressBlockGroup->name],
        );

        $block->loadCount(AddressBlock::addressStateCounts());

        return AddressBlockData::from($block);
    }

    /**
     * @throws Throwable
     */
    public function update(
        UpdateAddressBlockRequest $request,
        AddressBlockGroup $addressBlockGroup,
        AddressBlock $addressBlock,
    ) {
        $this->connection->transaction(
            function () use ($request, $addressBlock): void {
                $rangeChanged =
                    ! IpAddress::same($addressBlock->base_ip, $request->string('base_ip')->toString()) ||
                    $addressBlock->prefix_length_from !== $request->integer('prefix_length_from') ||
                    $addressBlock->prefix_length_to !== $request->integer('prefix_length_to');

                if ($rangeChanged) {
                    $addressBlock->addresses()->delete();
                }

                $addressBlock->update($request->validated());

                if ($rangeChanged) {
                    $this->generateAddresses->execute($addressBlock);
                } elseif ($addressBlock->wasChanged('gateway')) {
                    $this->allocation->moveSystemReservations($addressBlock);
                }

                if ($addressBlock->wasChanged(['mac_address', 'gateway'])) {
                    dispatch(new BatchSyncNetworkSettingsJob($addressBlock));
                }
            },
        );

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_UPDATED,
            subject: $addressBlock,
            properties: [
                'base_ip' => $addressBlock->base_ip,
                'changed' => $addressBlock->getChangedAttributeNames(),
            ],
        );

        $addressBlock->loadCount(AddressBlock::addressStateCounts());

        return AddressBlockData::from($addressBlock);
    }

    /**
     * Moves the block, with its addresses, to another pool. The servers using it are resynced.
     */
    public function move(
        MoveAddressBlockRequest $request,
        AddressBlockGroup $addressBlockGroup,
        AddressBlock $addressBlock,
    ) {
        $source = $addressBlock->addressBlockGroup;
        $target = AddressBlockGroup::findOrFail($request->integer('address_block_group_id'));

        $addressBlock->addressBlockGroup()->associate($target)->save();

        dispatch(new BatchSyncNetworkSettingsJob($addressBlock));

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_MOVED,
            subject: $addressBlock,
            properties: [
                'base_ip' => $addressBlock->base_ip,
                'from' => $source->name,
                'to' => $target->name,
            ],
        );

        $addressBlock->loadCount(AddressBlock::addressStateCounts());

        return AddressBlockData::from($addressBlock)->toResponse($request)->setStatusCode(200);
    }

    public function destroy(AddressBlockGroup $addressBlockGroup, AddressBlock $addressBlock): Response
    {
        if ($addressBlock->addresses()->whereNotNull('server_id')->exists()) {
            throw RefusedException::conflict(
                'address_block_in_use',
                __('This address block cannot be deleted because it contains IP addresses currently assigned to servers.'),
            );
        }

        $addressBlockGroup->refuseIfNatPool(AddressBlockGroup::natBlocksFixed());

        $baseIp = $addressBlock->base_ip;

        $addressBlock->delete();

        Audit::record(
            AuditEvent::ADMIN_ADDRESS_BLOCK_DELETED,
            subject: $addressBlock,
            properties: ['base_ip' => $baseIp],
        );

        return response()->noContent();
    }
}
