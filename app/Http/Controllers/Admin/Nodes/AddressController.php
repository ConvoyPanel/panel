<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Ipam\IpamAddressData;
use App\Data\PaginationMeta;
use App\Enums\Network\AddressState;
use App\Http\Requests\Admin\Nodes\ResolveAddressRequest;
use App\Models\Filters\FiltersAddressWildcard;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersVlanTag;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Addresses\TypedAddressService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;

class AddressController
{
    public function index(Request $request, Node $node)
    {
        $query = $node->addresses();

        // On one bridge, only the pools that serve a server there with the VLAN tag of its own
        // given in `filter[vlan_tag]`, or with none when it's left out.
        $interfaceId = $request->input('filter.network_interface_id');
        $interface = is_numeric($interfaceId) ? $node->networkInterfaces()->find((int) $interfaceId) : null;

        if ($interface !== null) {
            $tag = $request->input('filter.vlan_tag');
            $query->whereIn(
                'address_blocks.address_block_group_id',
                $interface->poolsServing(is_numeric($tag) ? (int) $tag : null)->pluck('address_block_groups.id'),
            );
        }

        $addresses = QueryBuilder::for($query)
            ->with('server')
            ->defaultSort('-addresses.id')
            ->allowedSorts([AllowedSort::field('ip', 'addresses.ip')])
            ->allowedFilters([
                AllowedFilter::custom('*', new FiltersAddressWildcard),
                // Empty asks for unassigned addresses.
                AllowedFilter::custom('server_id', FiltersExactTyped::bigint())->nullable(),
                // The pools on one bridge, for picking a server's addresses:
                // its NIC can only reach those.
                AllowedFilter::custom('network_interface_id', FiltersExactTyped::bigint(), 'network_interfaces.id'),
                // Read with network_interface_id above.
                AllowedFilter::custom('vlan_tag', new FiltersVlanTag),
                AllowedFilter::custom('state', FiltersExactTyped::enum(AddressState::class), 'addresses.state'),
            ])
            ->paginate(PerPage::from($request))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($addresses, IpamAddressData::class);
    }

    /**
     * A free address someone typed, for a server on this node to take. In a
     * sparse pool the address usually has no row yet, and this writes it.
     */
    public function resolve(ResolveAddressRequest $request, Node $node, TypedAddressService $typed)
    {
        $interface = $request->filled('network_interface_id')
            ? NetworkInterface::findOrFail((int) $request->input('network_interface_id'))
            : null;

        // 200, not the 201 a POST gets by default: the address usually existed already.
        return response()->json([
            'data' => IpamAddressData::from($typed->resolve(
                (string) $request->input('ip'),
                $node,
                $interface,
                $request->filled('vlan_tag') ? $request->integer('vlan_tag') : null,
            )),
        ]);
    }
}
