<?php

namespace App\Http\Middleware;

use App\Auth\IdentityConfirmation;
use App\Exceptions\Http\RefusedException;
use Closure;
use Illuminate\Http\Request;

class RequireIdentityConfirmation
{
    public function handle(Request $request, Closure $next)
    {
        if (! IdentityConfirmation::isConfirmed($request->session())) {
            throw RefusedException::forbidden('identity_confirmation_required', __('Your identity must be confirmed to access this resource.'));
        }

        return $next($request);
    }
}
