<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\Overview\OverviewData;
use App\Services\Admin\BackgroundJobs;
use App\Services\Admin\OverviewService;
use App\Services\Admin\PanelHealthService;
use App\Services\Nodes\MissedStartService;
use Illuminate\Http\Request;

class OverviewController
{
    public function __invoke(Request $request, OverviewService $overview, PanelHealthService $health, BackgroundJobs $backgroundJobs, MissedStartService $missedStarts): OverviewData
    {
        $data = $overview->metrics();
        // Not among the cached figures: a stopped scheduler or a full disk is news at once, and
        // so is a server that was started again.
        $data->panel = $health->check($request);
        $data->backgroundJobs = $backgroundJobs->stopped();
        $data->missedStarts = $missedStarts->list();

        return $data;
    }
}
