<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Treats every API request as one that wants JSON, whatever its Accept header says.
 *
 * Without it a client that sends none, as curl and many HTTP libraries do, gets a redirect to `/`
 * for a failed validation and an HTML page for any other error.
 */
class ForceJsonResponse
{
    /** API routes a person opens in a browser, whose errors are pages. */
    private const PAGES = ['api/auth/oauth/*', 'api/auth/sso/*', 'api/docs', 'api/docs/client'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/*') && ! $request->is(self::PAGES)) {
            $request->headers->set('Accept', 'application/json');
        }

        return $next($request);
    }
}
