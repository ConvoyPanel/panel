<?php

namespace App\Models\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Spatie\QueryBuilder\Filters\Filter;

class FiltersServerWildcard implements Filter
{
    public function __invoke(Builder $query, $value, string $property): void
    {
        $value = SearchTerm::from($value);

        if ($value === '') {
            return;
        }

        $query->where(function (Builder $query) use ($value) {
            $query->whereLike('hostname', "%{$value}%")
                ->orWhereLike('name', "%{$value}%")
                // A uuid has no LIKE of its own.
                ->orWhereLike(DB::raw('uuid::text'), "%{$value}%")
                ->orWhereLike('uuid_short', "%{$value}%");
        });
    }
}
