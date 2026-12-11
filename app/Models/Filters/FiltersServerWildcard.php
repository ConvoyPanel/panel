<?php

namespace App\Models\Filters;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class FiltersServerWildcard implements Filter
{
    public function __invoke(Builder $query, $value, string $property): void
    {
        if ($value === '') {
            return;
        }

        $query->where(function (Builder $query) use ($value) {
            $query->whereLike('hostname', "%{$value}%")
                ->orWhereLike('name', "%{$value}%")
                ->orWhereLike('uuid', "%{$value}%")
                ->orWhereLike('uuid_short', "%{$value}%");
        });
    }
}
