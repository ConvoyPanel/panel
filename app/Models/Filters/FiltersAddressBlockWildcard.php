<?php

namespace App\Models\Filters;

use App\Support\MacAddress;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class FiltersAddressBlockWildcard implements Filter
{
    public function __invoke(Builder $query, $value, string $property): void
    {
        $value = SearchTerm::from($value);

        if ($value === '') {
            return;
        }

        $query->where(function (Builder $query) use ($value): void {
            $query->whereLike('name', "%{$value}%")
                ->orWhereLike('description', "%{$value}%");

            // base_ip and gateway are inet columns and mac_address is macaddr.
            // Comparing one with text that isn't an address is an error in
            // Postgres, not a miss.
            if (filter_var($value, FILTER_VALIDATE_IP) !== false) {
                $query->orWhere('base_ip', '=', $value)
                    ->orWhere('gateway', '=', $value);
            }

            if (MacAddress::isValid($value)) {
                $query->orWhere('mac_address', '=', MacAddress::normalize($value));
            }
        });
    }
}
