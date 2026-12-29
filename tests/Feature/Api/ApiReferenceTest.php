<?php

use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Api\CreateApplicationTokenService;

/**
 * The generated API reference at /api/docs. One generation per test is a few seconds, so this
 * checks the things that would make the reference useless rather than every endpoint.
 */
it('describes the application api', function (): void {
    $spec = $this->actingAs(User::factory()->create())
        ->getJson('/api/docs/application.json')
        ->assertOk()
        ->json();

    expect($spec['paths'])->toHaveKeys([
        '/servers',
        '/servers/{server}/backups',
        '/servers/{server}/settings/reinstall',
        '/webhooks',
    ])
        ->and($spec['components']['securitySchemes'])->toHaveKey('http');

    // Data classes are described field by field, not as an empty object.
    $server = $spec['components']['schemas']['ServerData'];
    expect($server['properties'])->toHaveKeys(['uuid', 'external_id', 'lifecycle'])
        ->and($server['properties']['lifecycle'])->toHaveKey('$ref');

    // Lists carry their item type.
    $list = $spec['paths']['/servers']['get']['responses']['200']['content']['application/json']['schema'];
    expect($list['properties']['data']['items']['$ref'])->toBe('#/components/schemas/ServerData');

    // The body of every write is read from its form request, including the ones whose rules
    // need the bound model.
    expect($spec['paths']['/users/{user}']['put'])->toHaveKey('requestBody')
        ->and($spec['paths']['/servers/{server}/settings/build']['patch'])->toHaveKey('requestBody');
});

it('describes the client api separately', function (): void {
    $spec = $this->actingAs(User::factory()->create())
        ->getJson('/api/docs/client.json')
        ->assertOk()
        ->json();

    expect(array_keys($spec['paths']))->toContain('/servers/{server}/backups')
        ->not->toContain('/webhooks');
});

describe('who can read it', function (): void {
    beforeEach(fn () => $this->documents = ['/api/docs/application.json', '/api/docs/client.json']);

    it('sends a signed-out browser to sign in, and says 401 to a program', function (): void {
        $this->get('/api/docs')->assertRedirect(url('/auth/login?redirect=%2Fapi%2Fdocs'));
        $this->get('/api/docs/client')->assertRedirect(url('/auth/login?redirect=%2Fapi%2Fdocs%2Fclient'));

        foreach ($this->documents as $document) {
            $this->get($document)->assertUnauthorized()->assertJsonStructure(['message']);
        }
    });

    it('is open to an account, a token of either kind, and anyone once public', function (Closure $as): void {
        $as();

        $this->get('/api/docs/client.json')->assertOk()->assertJsonStructure(['openapi', 'paths']);
    })->with([
        'an account' => [fn () => test()->actingAs(User::factory()->create())],
        'an application token' => [fn () => test()->withToken(
            app(CreateApplicationTokenService::class)->handle(null, 'docs', ['servers.view'])->plainTextToken,
        )],
        'an API key' => [fn () => test()->withToken(
            app(CreateAccountTokenService::class)->handle(User::factory()->create(), 'docs')->plainTextToken,
        )],
        'anyone' => [fn () => config(['convoy.api.docs_public' => true])],
    ]);

    it('is closed to a token that no longer works', function (Closure $spoil, int $status): void {
        $token = app(CreateApplicationTokenService::class)->handle(null, 'docs');
        $spoil($token->accessToken);

        $this->withToken($token->plainTextToken)->get('/api/docs/application.json')->assertStatus($status);
    })->with([
        'expired' => [fn ($token) => $token->forceFill(['expires_at' => now()->subDay()])->save(), 401],
        'used from another network' => [fn ($token) => $token->forceFill(['allowed_networks' => ['10.9.0.0/16']])->save(), 403],
    ]);
});
