<?php

namespace App\Models\Filters;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * A filter with a few values that each stand for a condition of their own, such as a server's
 * status. Several match what any of them does.
 *
 * @template TModel of Model
 *
 * @implements Filter<TModel>
 */
class FiltersOneOf implements ChecksValue, Filter
{
    /**
     * @param  list<string>  $values
     * @param  Closure(Builder<TModel>, string): mixed  $apply  the condition of one value
     */
    public function __construct(private readonly array $values, private readonly Closure $apply) {}

    public function problemWith(mixed $value): ?string
    {
        return array_diff(self::texts($value), $this->values) === [] ? null : self::accepting($this->values);
    }

    /** @param  list<string>  $values */
    public static function accepting(array $values): string
    {
        return __('This filter takes :values.', ['values' => implode(', ', $values)]);
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->where(function (Builder $either) use ($value) {
            foreach (self::texts($value) as $text) {
                $either->orWhere(fn (Builder $query) => ($this->apply)($query, $text));
            }
        });
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        // `true` and `false` arrive as booleans, and none of these filters takes them.
        $texts = array_map(fn (mixed $item): string => is_bool($item) ? var_export($item, true) : (string) $item, Arr::flatten([$value]));

        return array_values(array_filter($texts, fn (string $text): bool => $text !== ''));
    }
}
