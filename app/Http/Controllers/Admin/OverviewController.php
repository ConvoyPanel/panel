<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\Overview\OverviewData;
use App\Services\Admin\BackgroundJobs;
use App\Services\Admin\OverviewService;
use App\Services\Admin\PanelHealthService;
use Illuminate\Http\Request;

class OverviewController
{
    public function __invoke(Request $request, OverviewService $overview, PanelHealthService $health, BackgroundJobs $backgroundJobs): OverviewData
    {
        $data = $overview->metrics();
        // Not among the cached figures: a stopped scheduler or a full disk is news at once.
        $data->panel = $health->check($request);
        $data->backgroundJobs = $backgroundJobs->stopped();

        return $data;
    }
}
