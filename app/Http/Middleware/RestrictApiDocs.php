<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the API reference to people with an account, unless `API_DOCS_PUBLIC` opens it.
 *
 * The OpenAPI documents take an API token too, of either kind and with any abilities, since what
 * fetches them is usually a program that generates a client.
 */
class RestrictApiDocs
{
    public function __construct(private Pipeline $pipeline) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (config('convoy.api.docs_public') || app()->isLocal() || $request->user() !== null) {
            return $next($request);
        }

        if (! str_ends_with($request->path(), '.json')) {
            return redirect()->to('/auth/login?'.http_build_query(['redirect' => '/'.$request->path()]));
        }

        Auth::shouldUse('sanctum');

        if ($request->user() === null) {
            throw new AuthenticationException;
        }

        return $this->pipeline->send($request)->through([
            EnforceAccountSuspension::class,
            EnforceTokenNetworkRestrictions::class,
            EnforceTokenCreator::class,
        ])->then($next);
    }
}
