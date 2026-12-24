<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use LogicException;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * Rows whose timestamp is at or after (`since`), or at or before (`until`), a
 * point in time.
 *
 * Postgres fails the query for text it can't read as a time.
 */
class FiltersTimestampBound implements ChecksValue, Filter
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
        $query->where($query->qualifyColumn($property), $this->operator, self::time($value) ?? throw new LogicException('Not a time.'));
    }

    public function problemWith(mixed $value): ?string
    {
        return self::time($value) === null
            ? __('This filter takes a time in ISO 8601, such as 2026-12-01T10:00:00Z.')
            : null;
    }

    private static function time(mixed $value): ?CarbonInterface
    {
        // The times in the panel's answers end in `+00:00`, and a `+` that isn't encoded in an
        // address reads as a space.
        return ColumnValue::timestamp(is_string($value) ? preg_replace('/(T[\d:.]+) (?=\d{2}:?\d{2}$)/', '$1+', $value) : $value);
    }
}
