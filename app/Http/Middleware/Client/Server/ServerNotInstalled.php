<?php

namespace App\Http\Middleware\Client\Server;

use App\Exceptions\Http\RefusedException;
use App\Models\Server;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ServerNotInstalled
{
    /**
     * Checks that the server is installed before allowing access through the route.
     */
    public function handle(
        Request $request,
        Closure $next,
    ): Response {
        /** @var Server|null $server */
        $server = $request->route()->parameter('server');

        if (! $server instanceof Server) {
            throw RefusedException::notFound(
                'server_not_found',
                __('No server resource was located in the request parameters.'),
            );
        }

        if (! $server->isInstalled()) {
            throw RefusedException::forbidden(
                'server_not_installed',
                __('Access to this resource is not allowed due to the current non-installation state.'),
            );
        }

        return $next($request);
    }
}
