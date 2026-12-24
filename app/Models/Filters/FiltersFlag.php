<?php

namespace App\Models\Filters;

use App\Support\Database\ColumnValue;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * A yes or no that no column holds. One that a column does is {@see FiltersExactTyped::boolean()}.
 *
 * @template TModel of Model
 *
 * @implements Filter<TModel>
 */
class FiltersFlag implements ChecksValue, Filter
{
    /** @param  Closure(Builder<TModel>, bool): mixed  $apply */
    public function __construct(private readonly Closure $apply) {}

    public function problemWith(mixed $value): ?string
    {
        return ColumnValue::boolean($value) === null ? FiltersOneOf::accepting(['true', 'false']) : null;
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        ($this->apply)($query, (bool) ColumnValue::boolean($value));
    }
}
