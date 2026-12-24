<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\Overview\NodeMissedStartsData;
use App\Data\Admin\Overview\OverviewData;
use App\Enums\Admin\AdminPermission;
use App\Services\Admin\BackgroundJobs;
use App\Services\Admin\OverviewService;
use App\Services\Admin\PanelHealthService;
use App\Services\Admin\SetupProgress;
use App\Services\Nodes\MissedStartService;
use App\Support\Admin\AdminPermissions;
use Illuminate\Http\Request;
use Spatie\LaravelData\DataCollection;

class OverviewController
{
    public function __invoke(
        Request $request,
        OverviewService $overview,
        PanelHealthService $health,
        BackgroundJobs $backgroundJobs,
        MissedStartService $missedStarts,
        SetupProgress $setup,
    ): OverviewData {
        $data = clone $overview->metrics();
        // Not among the cached figures: a stopped scheduler, a full disk or a server that was
        // started again is news at once, and a step just done has to be checked off when the
        // admin comes back.
        $data->panel = $health->check($request);
        $data->backgroundJobs = $backgroundJobs->stopped();
        $data->setup = $setup->check();

        // Every role with the dashboard gets its totals. Which servers those are is for one that
        // may see servers.
        if (AdminPermissions::heldBy($request, AdminPermission::SERVERS_READ)) {
            $data->missedStarts = $missedStarts->list();
        } else {
            $data->missedStarts = NodeMissedStartsData::collect([], DataCollection::class);
            $data->servers = clone $data->servers;
            $data->servers->onlyFailed = null;
            $data->servers->onlyFlagged = null;
        }

        return $data;
    }
}
