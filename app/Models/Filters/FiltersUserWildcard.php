<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class FiltersUserWildcard implements Filter
{
    public function __invoke(Builder $query, $value, string $property): void
    {
        $value = SearchTerm::from($value);

        if ($value === '') {
            return;
        }

        // Grouped, so these alternatives widen only this filter rather than
        // escaping alongside every other constraint on the query.
        $query->where(function (Builder $query) use ($value): void {
            // `id` is a bigint: on Postgres, comparing it against a term that
            // is not a number, or one past its range, is an error rather than
            // a miss, so a search for a name used to 500 instead of matching it.
            $id = ColumnValue::bigint($value);

            if ($id !== null) {
                $query->orWhere('id', $id);
            }

            $query->orWhereLike('email', "%{$value}%")
                ->orWhereLike('name', "%{$value}%");
        });
    }
}
