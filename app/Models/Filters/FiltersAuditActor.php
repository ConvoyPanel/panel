<?php

namespace App\Models\Filters;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

/**
 * What this person did, and what staff did in their account.
 *
 * @implements Filter<AuditLog>
 */
class FiltersAuditActor implements ChecksValue, Filter
{
    private readonly FiltersExactTyped $isId;

    public function __construct()
    {
        $this->isId = FiltersExactTyped::bigint();
    }

    public function problemWith(mixed $value): ?string
    {
        return $this->isId->problemWith($value);
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        $query->where(fn (Builder $either) => $either
            ->where(fn (Builder $actor) => ($this->isId)($actor, $value, 'actor_id'))
            ->orWhere(fn (Builder $actedAs) => ($this->isId)($actedAs, $value, 'acted_as_id')));
    }
}
