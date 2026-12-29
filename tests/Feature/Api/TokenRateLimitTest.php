<?php

use App\Enums\Api\ApiKeyType;
use App\Models\User;
use App\Services\Api\CreateApplicationTokenService;

/**
 * One request budget per token, on both token APIs. The panel's browser session is not limited.
 */
beforeEach(function (): void {
    config(['convoy.api.rate_limit' => 3]);
});

it('limits an application token per minute', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $token = app(CreateApplicationTokenService::class)->handle($admin, 'ci')->plainTextToken;

    foreach (range(1, 3) as $_) {
        $this->withToken($token)->getJson('/api/application/v1/isos')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', 3);
    }

    $this->withToken($token)->getJson('/api/application/v1/isos')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
});

it('limits a personal token on the client api', function (): void {
    $user = User::factory()->create();
    $token = $user->createToken('cli', ApiKeyType::ACCOUNT, ['servers:read'])->plainTextToken;

    foreach (range(1, 3) as $_) {
        $this->withToken($token)->getJson('/api/client/v1/servers')->assertOk();
    }

    $this->withToken($token)->getJson('/api/client/v1/servers')->assertTooManyRequests();
});

it('counts each token separately', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $service = app(CreateApplicationTokenService::class);
    $first = $service->handle($admin, 'one')->plainTextToken;
    $second = $service->handle($admin, 'two')->plainTextToken;

    foreach (range(1, 3) as $_) {
        $this->withToken($first)->getJson('/api/application/v1/isos')->assertOk();
    }

    $this->app['auth']->forgetGuards();

    $this->withToken($second)->getJson('/api/application/v1/isos')->assertOk();
});

it('does not limit the panel session', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 5) as $_) {
        $this->actingAs($user)->getJson('/api/client/v1/servers')->assertOk();
    }
});

it('does not limit an application token restricted to an allowlist', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $token = app(CreateApplicationTokenService::class)
        ->handle($admin, 'billing', allowedNetworks: ['127.0.0.1/32'])
        ->plainTextToken;

    foreach (range(1, 5) as $_) {
        $this->withToken($token)->getJson('/api/application/v1/isos')
            ->assertOk()
            ->assertHeaderMissing('X-RateLimit-Limit');
    }
});

it('refuses an allowlisted token from elsewhere before the limit is skipped', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $token = app(CreateApplicationTokenService::class)
        ->handle($admin, 'billing', allowedNetworks: ['203.0.113.0/24'])
        ->plainTextToken;

    $this->withToken($token)->getJson('/api/application/v1/isos')
        ->assertForbidden()
        ->assertJsonPath('code', 'token_ip_not_allowed');
});

it('can be turned off', function (): void {
    config(['convoy.api.rate_limit' => 0]);
    $admin = User::factory()->create(['is_root_admin' => true]);
    $token = app(CreateApplicationTokenService::class)->handle($admin, 'ci')->plainTextToken;

    foreach (range(1, 5) as $_) {
        $this->withToken($token)->getJson('/api/application/v1/isos')->assertOk();
    }
});
