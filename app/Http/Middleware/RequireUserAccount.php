<?php

namespace App\Http\Middleware;

use App\Models\SystemActor;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Turns an application token away from the client API. It signs in as the panel, which has no
 * account there and no servers of its own.
 */
class RequireUserAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var object|null $actor */
        $actor = $request->user();

        if ($actor instanceof SystemActor) {
            throw new AccessDeniedHttpException(__('The client API takes a personal access token, not an application token.'));
        }

        return $next($request);
    }
}
