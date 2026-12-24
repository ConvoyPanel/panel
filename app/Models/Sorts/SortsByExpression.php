<?php

namespace App\Models\Sorts;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedSort;
use Spatie\QueryBuilder\Sorts\Sort;

/**
 * Sorts a list by a column or any other SQL expression. Rows without a value go last either way,
 * and ties end on the id, so a page boundary falls in the same place on every request.
 */
class SortsByExpression implements Sort
{
    /** @param list<mixed> $bindings */
    public function __construct(private string $expression, private array $bindings = []) {}

    /** @param list<mixed> $bindings */
    public static function named(string $name, string $expression, array $bindings = []): AllowedSort
    {
        return AllowedSort::custom($name, new self($expression, $bindings));
    }

    /** Text in alphabetical order, whatever its case. An empty string counts as no value. */
    public static function text(string $name, string $expression): AllowedSort
    {
        return self::named($name, self::alphabetical($expression));
    }

    /**
     * SQL that puts text in the order a person would: accents with their letter, and numbers by
     * their value. `lower` is for a PostgreSQL without ICU (see the convoy_natural migration).
     */
    public static function alphabetical(string $expression): string
    {
        return "lower(nullif({$expression}, '')) collate convoy_natural";
    }

    public function __invoke(Builder $query, bool $descending, string $property): void
    {
        $direction = $descending ? 'desc' : 'asc';

        $query
            ->orderByRaw("{$this->expression} {$direction} nulls last", $this->bindings)
            ->orderBy($query->qualifyColumn('id'), $direction);
    }
}
