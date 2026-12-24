<?php

namespace App\Models\Filters;

use App\Models\Address;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * An address, the start of one, or a network, in {@see AddressSearch}.
 *
 * @implements Filter<Address>
 */
class FiltersAddressTerm implements ChecksValue, Filter
{
    public function problemWith(mixed $value): ?string
    {
        return AddressSearch::isFor(trim(SearchTerm::from($value)))
            ? null
            : __('This filter takes an IP address, the start of one, or a network such as 203.0.113.0/28.');
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        AddressSearch::apply($query, trim(SearchTerm::from($value)));
    }
}
