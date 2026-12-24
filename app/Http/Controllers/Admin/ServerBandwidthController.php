<?php

namespace App\Http\Controllers\Admin;

use App\Data\PaginationMeta;
use App\Data\Server\Bandwidth\ServerBandwidthData;
use App\Data\Server\Bandwidth\ServerBandwidthSummaryData;
use App\Models\Filters\FiltersExactText;
use App\Models\Filters\FiltersExactTyped;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;

/**
 * What servers used, for whoever bills for it.
 */
class ServerBandwidthController
{
    public function index(Request $request)
    {
        $servers = QueryBuilder::for(Server::query())
            ->with('lastBandwidthPeriod')
            ->defaultSort('id')
            ->allowedSorts([
                'id',
                SortsByExpression::text('name', 'servers.name'),
                SortsByExpression::named('usage', 'servers.bandwidth_usage'),
            ])
            ->allowedFilters([
                AllowedFilter::custom('user_id', FiltersExactTyped::bigint()),
                AllowedFilter::custom('node_id', FiltersExactTyped::bigint()),
                AllowedFilter::custom('external_id', new FiltersExactText),
            ])
            ->paginate(PerPage::from($request))
            ->appends($request->query());

        return PaginationMeta::paginate($servers, ServerBandwidthSummaryData::class);
    }

    public function show(Server $server): ServerBandwidthData
    {
        return ServerBandwidthData::from($server);
    }
}
