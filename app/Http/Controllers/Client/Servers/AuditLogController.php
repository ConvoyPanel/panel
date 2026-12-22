<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Audit\AuditLogData;
use App\Data\PaginationMeta;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Server;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * The server's activity feed, as shown to whoever can reach the server.
 *
 * Scoped to this server as the subject and, for non-admins, to the events the catalog marks
 * client-visible that happened since the current owner got the server. Actions staff took on the server do appear here; whether the individual
 * admin is named is governed by AuditSettings::$reveal_staff_identity, applied in AuditActorData.
 */
class AuditLogController
{
    public function __invoke(Request $request, Server $server)
    {
        $query = QueryBuilder::for($server->auditLogs())
            // Eager loaded so a page of entries does not issue a query per row for the actor and
            // the thing acted on.
            ->with(['actor', 'subject'])
            ->allowedFilters(['event', AllowedFilter::custom('batch', FiltersExactTyped::uuid())])
            ->defaultSort('-created_at')
            ->allowedSorts(['created_at']);

        if (! $request->user()?->isAdmin()) {
            $query->clientVisible();

            // A new owner's feed starts when they got the server. Before that it holds the previous
            // owner's name and the emails of the people they shared it with.
            if ($server->owner_changed_at !== null) {
                $query->where('created_at', '>=', $server->owner_changed_at);
            }
        }

        $logs = $query
            ->paginate(PerPage::from($request, 25))
            ->appends($request->query());

        return PaginationMeta::paginate($logs, AuditLogData::class);
    }
}
