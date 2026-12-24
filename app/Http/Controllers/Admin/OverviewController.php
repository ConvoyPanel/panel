<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\Overview\OverviewData;
use App\Services\Admin\BackgroundJobs;
use App\Services\Admin\OverviewService;

class OverviewController
{
    public function __invoke(OverviewService $overview, BackgroundJobs $backgroundJobs): OverviewData
    {
        $data = $overview->metrics();
        // Not among the cached figures: a stopped scheduler is news at once.
        $data->backgroundJobs = $backgroundJobs->stopped();

        return $data;
    }
}
