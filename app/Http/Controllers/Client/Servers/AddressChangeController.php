<?php

namespace App\Http\Controllers\Client\Servers;

use App\Models\Server;
use App\Services\Servers\ServerAddressChangeService;
use Illuminate\Http\Response;

class AddressChangeController
{
    /** Dismisses the notice that a move changed the server's addresses. */
    public function destroy(Server $server, ServerAddressChangeService $changes): Response
    {
        $changes->dismiss($server);

        return response()->noContent();
    }
}
