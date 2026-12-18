<?php

namespace App\Actions\Auth;

use App\Auth\PendingOAuthLink;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;

/**
 * Links the provider identity this browser was asked to sign in for, once a password sign-in
 * with no second factor has succeeded. An account with a second factor gets here through the
 * challenge instead, which does the same. See {@see PendingOAuthLink}.
 */
class LinkPendingOAuthIdentity
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user instanceof User && $request->hasSession()) {
            PendingOAuthLink::complete($request->session(), $user);
        }

        return $next($request);
    }
}
