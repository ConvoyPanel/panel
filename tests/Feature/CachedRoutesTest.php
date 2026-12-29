<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A container caches the routes when it starts, and the cached table can match in another order
 * than the one development and the other tests use.
 */

/** Something each kind of route parameter accepts. The first that fits is used. */
const ROUTE_PARAMETER_SAMPLES = [
    '1',
    'sample',
    '01234567-89ab-4cde-8f01-23456789abcd/0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef',
];

/** An address that belongs to the route. */
function addressOf(Route $route): string
{
    return '/'.ltrim(preg_replace_callback('/\{(\w+)(?::\w+)?\??\}/', function (array $matches) use ($route) {
        $pattern = $route->wheres[$matches[1]] ?? '[^/]+';

        return collect(ROUTE_PARAMETER_SAMPLES)->first(fn (string $sample): bool => preg_match("#^(?:{$pattern})$#", $sample) === 1)
            ?? throw new LogicException("Add a sample that fits {{$matches[1]}} of {$route->uri()}.");
    }, $route->uri()), '/');
}

beforeEach(function () {
    $file = storage_path('framework/testing/routes-'.Str::random(12).'.php');
    $_SERVER['APP_ROUTES_CACHE'] = $_ENV['APP_ROUTES_CACHE'] = $file;

    try {
        Artisan::call('route:cache');

        require $file;
    } finally {
        unset($_SERVER['APP_ROUTES_CACHE'], $_ENV['APP_ROUTES_CACHE']);
        @unlink($file);
    }
});

it('answers every address with its own route', function () {
    $routes = app('router')->getRoutes();

    $shadowed = collect($routes->getRoutes())
        ->filter(fn (Route $route): bool => in_array('GET', $route->methods(), true))
        ->mapWithKeys(fn (Route $route): array => [
            $route->uri() => $routes->match(Request::create(addressOf($route)))->uri(),
        ])
        ->reject(fn (string $matched, string $uri): bool => $matched === $uri);

    expect($routes->getRoutes())->not->toBeEmpty()
        ->and($shadowed->all())->toBe([]);
});

it('gives a node the uploaded file behind a signed link', function () {
    $path = 'cached-routes-'.Str::random(12).'.iso';
    Storage::disk('artifacts')->put($path, 'an ISO');

    try {
        $response = $this->get(Storage::disk('artifacts')->temporaryUrl($path, now()->addMinute()));

        $response->assertOk();
        expect($response->streamedContent())->toBe('an ISO');
    } finally {
        Storage::disk('artifacts')->delete($path);
    }
});

it('refuses a link to an uploaded file without a signature', function () {
    $this->get('/storage/some.iso')->assertForbidden();
});
