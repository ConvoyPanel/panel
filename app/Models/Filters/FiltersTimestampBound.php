<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Rows whose timestamp is at or after (`since`), or at or before (`until`), a
 * point in time.
 *
 * Postgres fails the query for text it can't read as a time, so a value that
 * isn't one matches nothing, as with FiltersExactTyped.
 */
class FiltersTimestampBound implements Filter
{
    private function __construct(private readonly string $operator) {}

    public static function since(): self
    {
        return new self('>=');
    }

    public static function until(): self
    {
        return new self('<=');
    }

    public function __invoke(Builder $query, $value, string $property): void
    {
        $time = ColumnValue::timestamp($value);

        if ($time === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where($query->qualifyColumn($property), $this->operator, $time);
    }
}
