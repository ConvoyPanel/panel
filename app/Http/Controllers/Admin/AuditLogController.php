<?php

namespace App\Http\Controllers\Admin;

use App\Data\Audit\AuditLogData;
use App\Data\PaginationMeta;
use App\Models\AuditLog;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Filters\FiltersTimestampBound;
use App\Models\Filters\SearchTerm;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * The panel-wide audit feed. Unfiltered by visibility — this route is already admin-only, and the
 * client-visibility flag exists to keep things out of *customer* views, not out of this one.
 */
class AuditLogController
{
    public function __invoke(Request $request)
    {
        // One line for entries recorded together, such as a tag put on 400 servers. Not when asked
        // about one subject, whose own entry has to show.
        $collapse = $request->boolean('collapse_batches') && ! $request->filled('filter.subject_id');

        $logs = QueryBuilder::for(AuditLog::query()->when($collapse, fn (Builder $query) => $query->collapseBatches()))
            ->with(['actor', 'subject'])
            ->allowedFilters([
                'event',
                AllowedFilter::custom('batch', FiltersExactTyped::uuid()),
                // What this person did, and what staff did in their account.
                AllowedFilter::callback('actor_id', function (Builder $query, $value): void {
                    $is = FiltersExactTyped::bigint();

                    $query->where(fn (Builder $either) => $either
                        ->where(fn (Builder $actor) => $is($actor, $value, 'actor_id'))
                        ->orWhere(fn (Builder $actedAs) => $is($actedAs, $value, 'acted_as_id')));
                }),
                // Everything one token did, while it still exists. After it is revoked its
                // entries keep the name but lose the id, so they are found by actor and time.
                AllowedFilter::custom('api_token_id', FiltersExactTyped::bigint()),
                AllowedFilter::custom('subject_id', FiltersExactTyped::bigint()),
                AllowedFilter::exact('subject_type'),
                // Prefix match on the dotted event key, so "filter[area]=admin.node" pulls back
                // every node event without the caller naming each one.
                AllowedFilter::callback('area', fn ($query, $value) => $query->where(
                    // Wildcards stripped from the input so a caller cannot turn the prefix match
                    // into an arbitrary LIKE pattern.
                    'event', 'like', str_replace(['%', '_'], '', SearchTerm::from($value)).'%',
                )),
                AllowedFilter::custom('since', FiltersTimestampBound::since(), 'created_at'),
                AllowedFilter::custom('until', FiltersTimestampBound::until(), 'created_at'),
            ])
            ->defaultSort('-created_at')
            ->allowedSorts(['created_at'])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($logs, AuditLogData::class);
    }
}
