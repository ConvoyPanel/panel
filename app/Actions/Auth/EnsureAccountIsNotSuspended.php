<?php

namespace App\Actions\Auth;

use App\Auth\AccountSuspension;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Fortify;

/**
 * Refuses a password sign-in for a suspended account.
 *
 * After the credentials are proven, so the message says nothing about addresses that have no
 * account, and the half-made session is torn down.
 */
class EnsureAccountIsNotSuspended
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (! AccountSuspension::permits($user)) {
            Auth::guard()->logout();
            AccountSuspension::ensure($user, Fortify::username());
        }

        return $next($request);
    }
}
