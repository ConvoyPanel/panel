<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Ipam\IpamAddressData;
use App\Data\PaginationMeta;
use App\Http\Requests\Admin\Nodes\ResolveAddressRequest;
use App\Models\Filters\FiltersAddressWildcard;
use App\Models\Filters\FiltersExactTyped;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Addresses\TypedAddressService;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\QueryBuilder;

class AddressController
{
    public function index(Request $request, Node $node)
    {
        $addresses = QueryBuilder::for($node->addresses())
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
                AllowedFilter::exact('state', 'addresses.state'),
            ])
            ->paginate(min($request->query('per_page', 50), 100))->appends(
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
            'data' => IpamAddressData::from($typed->resolve((string) $request->input('ip'), $node, $interface)),
        ]);
    }
}
