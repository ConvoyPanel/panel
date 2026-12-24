<?php

namespace App\Models\Filters;

use App\Models\AuditLog;
use App\Support\Database\ColumnValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * What this person did, and what staff did in their account.
 *
 * @implements Filter<AuditLog>
 */
class FiltersAuditActor implements ChecksValue, Filter
{
    public function problemWith(mixed $value): ?string
    {
        return FiltersExactTyped::bigint()->problemWith($value);
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $ids = array_map(ColumnValue::bigint(...), Arr::flatten([$value]));

        $query->where(fn (Builder $either) => $either
            ->whereIn('actor_id', $ids)
            ->orWhereIn('acted_as_id', $ids));
    }
}
