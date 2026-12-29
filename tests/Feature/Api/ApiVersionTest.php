<?php

use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Route;

/*
 * The two APIs that programs call have their version in the path. Addresses from before that say
 * where they went. Without this, a billing module that wasn't updated reads a plain 404, which
 * for a server means that it's gone.
 */

it('says where an address without a version is now', function (string $method, string $old, string $new): void {
    $this->json($method, $old)
        ->assertNotFound()
        ->assertExactJson([
            'message' => "This address needs a version: {$new}",
            'code' => 'api_version_missing',
        ]);
})->with([
    ['GET', '/api/application/servers?filter[external_id]=7', '/api/application/v1/servers'],
    ['POST', '/api/application/servers/7/settings/suspend', '/api/application/v1/servers/7/settings/suspend'],
    ['GET', '/api/client/user', '/api/client/v1/user'],
    ['GET', '/api/client', '/api/client/v1'],
]);

it('says so with a token too, and without an Accept header', function (): void {
    $token = app(CreateApplicationTokenService::class)->handle(admin(), 'billing')->plainTextToken;

    $this->withToken($token)->get('/api/application/users')
        ->assertNotFound()->assertJsonPath('code', 'api_version_missing');
});

it('says nothing about a version that is there', function (string $path): void {
    $this->getJson($path)->assertNotFound()->assertJsonPath('code', 'not_found');
})->with(['/api/application/v1/nothing', '/api/application/v2/servers', '/api/client/v1', '/api/admin/nothing', '/api/nothing']);

it('has no address without a version', function (): void {
    $without = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($route) => $route->uri())
        ->filter(fn (string $uri) => preg_match('#^api/(application|client)(?!/v\d+/)#', $uri) === 1);

    expect($without->all())->toBe([]);
});
