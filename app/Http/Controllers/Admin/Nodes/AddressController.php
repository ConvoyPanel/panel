<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Ipam\IpamAddressData;
use App\Data\PaginationMeta;
use App\Models\Filters\FiltersAddressWildcard;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Node;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

class AddressController
{
    public function index(Request $request, Node $node)
    {
        $addresses = QueryBuilder::for($node->addresses())
            ->with('server')
            ->defaultSort('-addresses.id')
            ->allowedFilters([
                AllowedFilter::custom('*', new FiltersAddressWildcard),
                // Empty asks for unassigned addresses.
                AllowedFilter::custom('server_id', FiltersExactTyped::bigint())->nullable(),
            ])
            ->paginate(min($request->query('per_page', 50), 100))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($addresses, IpamAddressData::class);
    }
}
