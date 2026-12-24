<?php

namespace App\Http\Controllers\Client\Servers;

use App\Models\Server;
use App\Services\Servers\ServerResourceService;
use Illuminate\Http\Request;

class ResourceController
{
    public function __construct(
        private ServerResourceService $resourceService
    ) {}

    /** @response array{data: array{used_bytes: int, total_bytes: int}} */
    public function __invoke(Request $request, Server $server)
    {
        $usage = $this->resourceService->getStorageUsage($server);

        return response()->json([
            'data' => $usage,
        ]);
    }
}
