<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Filters\FiltersExact;

/**
 * An exact filter on a column that isn't text: an ID, a flag, a UUID, an IP
 * or a MAC address.
 *
 * QueryBuilder's own exact filter hands the value to Postgres as it came, and
 * Postgres fails the query for one the column can't hold, such as
 * `filter[user_id]=abc` or an ID past the bigint range. Those values are left
 * out here, so they match nothing, like an ID that no row has.
 */
class FiltersExactTyped extends FiltersExact
{
    /**
     * @param  Closure(mixed): mixed  $cast  the value as the column holds it, or null if it can't
     */
    private function __construct(private readonly Closure $cast)
    {
        parent::__construct();
    }

    public static function bigint(): self
    {
        return new self(ColumnValue::bigint(...));
    }

    public static function integer(): self
    {
        return new self(ColumnValue::integer(...));
    }

    public static function boolean(): self
    {
        return new self(ColumnValue::boolean(...));
    }

    public static function uuid(): self
    {
        return new self(ColumnValue::uuid(...));
    }

    public static function inet(): self
    {
        return new self(ColumnValue::inet(...));
    }

    public static function macaddr(): self
    {
        return new self(ColumnValue::macaddr(...));
    }

    public function __invoke(Builder $query, $value, string $property)
    {
        // A nullable filter left empty, which asks for the rows without one.
        if ($value === null) {
            parent::__invoke($query, null, $property);

            return;
        }

        $values = array_map($this->cast, Arr::flatten((array) $value));

        // Always a list: an empty one matches nothing.
        parent::__invoke($query, array_values(array_filter($values, fn ($value) => $value !== null)), $property);
    }
}
