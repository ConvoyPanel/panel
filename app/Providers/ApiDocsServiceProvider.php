<?php

namespace App\Providers;

use App\Http\Middleware\DenyApiTokenAccess;
use App\Support\Api\Area;
use App\Support\OpenApi\ReferenceText;
use Closure;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Illuminate\Routing\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

/**
 * The API reference, generated from the routes, form requests and Data classes.
 *
 * Two documents, one per token API: `/api/docs` for the application API and `/api/docs/client`
 * for the client API. Under /api so the SPA's catch-all route leaves them alone. Who may read
 * them is up to App\Http\Middleware\RestrictApiDocs.
 */
class ApiDocsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Scramble::ignoreDefaultRoutes();

        // Both APIs also have endpoints that only a signed-in browser can use, such as creating tokens.
        $tokenRoutes = fn (Area $area): Closure => fn (Route $route): bool => Str::startsWith($route->uri, "{$area->value}/")
            && ! in_array(DenyApiTokenAccess::class, $route->gatherMiddleware(), true);

        $bearer = fn (OpenApi $openApi) => $openApi->secure(SecurityScheme::http('bearer'));

        // First, or it would inherit the application API's text.
        Scramble::registerApi('client', [
            'api_path' => Area::CLIENT->value,
            'export_path' => 'storage/app/api-docs/client.json',
            'info' => [
                'version' => config('scramble.info.version'),
                'description' => 'The client API: a user\'s own servers, for a personal access token. See docs/api.md for authentication and limits.',
            ],
            'ui' => ['title' => 'Convoy Client API'],
        ])
            ->routes($tokenRoutes(Area::CLIENT))
            ->withDocumentTransformers([$bearer, new ReferenceText('client')])
            ->expose(ui: 'api/docs/client', document: 'api/docs/client.json');

        Scramble::configure()
            ->routes($tokenRoutes(Area::APPLICATION))
            ->withDocumentTransformers([$bearer, new ReferenceText('application')])
            ->expose(ui: 'api/docs', document: 'api/docs/application.json');
    }
}
