<?php

namespace App\Http\Middleware;

use App\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the language for a request: the signed-in person's choice, then the browser's, then the
 * panel default. The page is served with it as `<html lang>`, which the SPA boots from.
 *
 * A bearer-token request is always English. Integrations parse the API's messages, so they don't
 * change with the language of whoever owns the token, or with the panel default.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next, ?string $locale = null): Response
    {
        App::setLocale(Locales::toLaravel($locale ?? $this->resolve($request)));

        return $next($request);
    }

    private function resolve(Request $request): string
    {
        if ($request->bearerToken() !== null) {
            return Locales::SOURCE;
        }

        $chosen = $request->user('web')?->locale;

        if ($chosen !== null && in_array($chosen, Locales::selectable(), true)) {
            return $chosen;
        }

        return Locales::fromBrowser($request) ?? Locales::default();
    }
}
