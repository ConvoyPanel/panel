<?php

namespace App\Http\Middleware\Admin\Server;

use App\Enums\Server\ServerLifecycle;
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

        if ($server->lifecycle === ServerLifecycle::DELETING || $server->lifecycle === ServerLifecycle::DELETION_FAILED) {
            throw new ServerUnavailableException($server);
        }

        return $next($request);
    }
}
