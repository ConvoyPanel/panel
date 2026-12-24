<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\Bandwidth\ServerBandwidthData;
use App\Models\Server;

class BandwidthController
{
    public function __invoke(Server $server): ServerBandwidthData
    {
        return ServerBandwidthData::from($server);
    }
}
