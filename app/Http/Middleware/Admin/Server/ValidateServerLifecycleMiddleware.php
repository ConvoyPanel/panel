<?php

namespace App\Http\Middleware\Admin\Server;

use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Models\Server;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateServerLifecycleMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $server = $request->route()->parameter('server');

        if (! $server instanceof Server) {
            throw RefusedException::notFound('server_not_found', __('Server not found'));
        }

        if ($server->lifecycle->isBeingDeleted()) {
            throw new ServerUnavailableException($server, isForSuspension: false);
        }

        return $next($request);
    }
}
