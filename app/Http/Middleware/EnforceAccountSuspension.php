<?php

namespace App\Http\Middleware;

use App\Auth\AccountSuspension;
use App\Exceptions\Http\RefusedException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Turns a suspended account away from every API, whether it came in with a session or an API key.
 */
class EnforceAccountSuspension
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AccountSuspension::permits($request->user())) {
            throw RefusedException::forbidden('account_suspended', AccountSuspension::message());
        }

        return $next($request);
    }
}
