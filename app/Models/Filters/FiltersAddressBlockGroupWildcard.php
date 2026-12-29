<?php

namespace App\Models\Filters;

use Illuminate\Database\Eloquent\Builder;
use IPLib\Factory as IPFactory;
use Spatie\QueryBuilder\Filters\Filter;

class FiltersAddressBlockGroupWildcard implements Filter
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

            // An address or a network finds the pool whose block it's in, and part of one the blocks
            // that start with it.
            if (IPFactory::parseRangeString($value) !== null && preg_match('#^[\da-f.:]+(/\d+)?$#i', $value)) {
                $query->orWhereHas('addressBlocks', fn (Builder $blocks) => $blocks
                    ->whereRaw('set_masklen(base_ip, prefix_length_from) && ?::inet', [$value]));
            } elseif (preg_match('/^[\da-f]*[.:][\da-f.:]*$/i', $value)) {
                $query->orWhereHas('addressBlocks', fn (Builder $blocks) => $blocks
                    ->whereRaw('host(base_ip) LIKE ?', [strtolower($value).'%']));
            }
        });
    }
}
