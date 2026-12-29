<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use BackedEnum;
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
 * `filter[user_id]=abc` or an ID past the bigint range.
 */
class FiltersExactTyped extends FiltersExact implements ChecksValue
{
    /**
     * @param  Closure(mixed): mixed  $cast  the value as the column holds it, or null if it can't
     * @param  Closure(): string  $accepting  says what the filter takes
     */
    private function __construct(private readonly Closure $cast, private readonly Closure $accepting)
    {
        parent::__construct();
    }

    public static function bigint(): self
    {
        return new self(ColumnValue::bigint(...), fn () => __('This filter takes a number.'));
    }

    public static function integer(): self
    {
        return new self(ColumnValue::integer(...), fn () => __('This filter takes a number.'));
    }

    public static function boolean(): self
    {
        return new self(ColumnValue::boolean(...), fn (): string => FiltersOneOf::accepting(['true', 'false']));
    }

    public static function uuid(): self
    {
        return new self(ColumnValue::uuid(...), fn () => __('This filter takes a UUID.'));
    }

    public static function inet(): self
    {
        return new self(ColumnValue::inet(...), fn () => __('This filter takes an IP address.'));
    }

    public static function macaddr(): self
    {
        return new self(ColumnValue::macaddr(...), fn () => __('This filter takes a MAC address.'));
    }

    /**
     * A column that holds the values of an enum, as text.
     *
     * @param  class-string<BackedEnum>  $enum
     */
    public static function enum(string $enum): self
    {
        return self::text(array_map(strval(...), array_column($enum::cases(), 'value')));
    }

    /**
     * A text column that only ever holds these.
     *
     * @param  list<string>  $values
     * @param  ?string  $accepting  what the filter takes, when that's shorter than all of them
     */
    public static function text(array $values, ?string $accepting = null): self
    {
        return new self(
            fn (mixed $value) => in_array($value, $values, true) ? $value : null,
            fn (): string => $accepting ?? FiltersOneOf::accepting($values),
        );
    }

    public function problemWith(mixed $value): ?string
    {
        // An empty one between two commas asks for nothing.
        $given = array_filter(Arr::flatten([$value]), fn (mixed $item): bool => $item !== null && $item !== '');

        return in_array(null, array_map($this->cast, $given), true) ? ($this->accepting)() : null;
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
        parent::__invoke($query, array_values(array_filter($values, fn ($value): bool => $value !== null)), $property);
    }
}
