<?php

namespace App\Http\Middleware;

use App\Auth\AccountSuspension;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Turns a suspended account away from every API, whether it came in with a session or an API key.
 */
class EnforceAccountSuspension
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AccountSuspension::permits($request->user())) {
            throw new AccessDeniedHttpException(AccountSuspension::message());
        }

        return $next($request);
    }
}
