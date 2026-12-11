<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Ipam\IpamAddressData;
use App\Data\PaginationMeta;
use App\Models\Filters\FiltersAddressWildcard;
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
                // Empty asks for unassigned addresses. Anything else that
                // isn't an ID can't match, and Postgres refuses it as a bigint.
                AllowedFilter::callback('server_id', fn ($query, $value) => $value === null
                    ? $query->whereNull('server_id')
                    : $query->whereIn('server_id', array_values(array_filter(
                        (array) $value,
                        fn ($id) => ctype_digit((string) $id),
                    ))))->nullable(),
            ])
            ->paginate(min($request->query('per_page', 50), 100))->appends(
                $request->query(),
            );

        return PaginationMeta::paginate($addresses, IpamAddressData::class);
    }
}
