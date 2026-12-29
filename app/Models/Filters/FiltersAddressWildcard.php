<?php

namespace App\Models\Filters;

use App\Support\MacAddress;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Searches addresses by part of the IP, by ID, or by their block's MAC.
 *
 * `ip` is an inet column and has no LIKE, so it is matched through `host()`,
 * the bare address as text. A MAC is only compared when the search is one,
 * since the macaddr column refuses anything else.
 */
class FiltersAddressWildcard implements Filter
{
    public function __invoke(Builder $query, $value, string $property): void
    {
        $values = array_filter((array) $value, fn ($value) => $value !== null && $value !== '');

        if ($values === []) {
            return;
        }

        $query->where(function (Builder $query) use ($values): void {
            foreach ($values as $value) {
                $value = (string) $value;

                $query->orWhereRaw('host(addresses.ip) LIKE ?', ['%'.strtolower($value).'%']);

                if (ctype_digit($value)) {
                    $query->orWhere('addresses.id', (int) $value);
                }

                if (MacAddress::isValid($value)) {
                    $query->orWhereHas(
                        'addressBlock',
                        fn (Builder $block) => $block->where('mac_address', MacAddress::normalize($value)),
                    );
                }
            }
        });
    }
}
