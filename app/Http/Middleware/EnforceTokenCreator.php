<?php

namespace App\Http\Middleware;

use App\Exceptions\Http\Api\TokenCreatorBlockedException;
use App\Models\PersonalAccessToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses an application token while the admin who created it is suspended or may not manage
 * tokens. The token acts as the panel rather than as them, so nothing else ties what it can do to
 * the access they still have. See {@see PersonalAccessToken::isCreatorBlocked()}.
 */
class EnforceTokenCreator
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->isCreatorBlocked()) {
            throw new TokenCreatorBlockedException;
        }

        return $next($request);
    }
}
