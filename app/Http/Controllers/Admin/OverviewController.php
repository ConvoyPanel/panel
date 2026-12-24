<?php

namespace App\Http\Controllers\Admin;

use App\Data\Admin\Overview\OverviewData;
use App\Services\Admin\OverviewService;
use App\Services\Admin\PanelHealthService;
use Illuminate\Http\Request;

class OverviewController
{
    public function __invoke(Request $request, OverviewService $overview, PanelHealthService $health): OverviewData
    {
        $data = $overview->metrics();
        $data->panel = $health->check($request);

        return $data;
    }
}
