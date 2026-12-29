<?php

use App\Enums\Api\ApiKeyType;
use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\Api\CreateAccountTokenService;
use App\Services\Api\CreateApplicationTokenService;
use Illuminate\Support\Facades\Auth;

/** @param list<string> $allowedNetworks */
function networkRestrictedToken(array $allowedNetworks): string
{
    $admin = User::factory()->create(['is_root_admin' => true]);

    return app(CreateApplicationTokenService::class)
        ->handle($admin, 'integration', ['isos:read'], $allowedNetworks)
        ->plainTextToken;
}

function callApplicationFrom(string $token, string $ip)
{
    return test()
        ->withServerVariables(['REMOTE_ADDR' => $ip])
        ->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/isos');
}

it('keeps an empty application-token allowlist unrestricted', function (): void {
    $token = networkRestrictedToken([]);

    callApplicationFrom($token, '198.51.100.10')->assertOk();
    callApplicationFrom($token, '2001:db8::10')->assertOk();
});

it('allows exact addresses and CIDR ranges from either IP family', function (array $rules, string $ip): void {
    callApplicationFrom(networkRestrictedToken($rules), $ip)->assertOk();
})->with([
    'exact IPv4' => [['198.51.100.10'], '198.51.100.10'],
    'IPv4 CIDR' => [['198.51.100.0/24'], '198.51.100.42'],
    'exact IPv6' => [['2001:db8::10'], '2001:db8::10'],
    'IPv6 CIDR' => [['2001:db8::/48'], '2001:db8:0:1::42'],
    'one of multiple rules' => [['192.0.2.10', '198.51.100.0/24'], '198.51.100.42'],
]);

it('returns a stable forbidden error outside the token allowlist', function (): void {
    $token = networkRestrictedToken(['198.51.100.0/24', '2001:db8::/48']);

    callApplicationFrom($token, '203.0.113.10')
        ->assertForbidden()
        ->assertExactJson([
            'message' => 'This token cannot be used from this IP address.',
            'code' => 'token_ip_not_allowed',
        ]);
});

it('does not trust a forwarded client address from an untrusted proxy', function (): void {
    $token = networkRestrictedToken(['198.51.100.10']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeader('X-Forwarded-For', '198.51.100.10')
        ->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/isos')
        ->assertForbidden();
});

it('uses the forwarded client address when the immediate proxy is trusted', function (): void {
    config()->set('trustedproxy.proxies', ['203.0.113.10']);
    $token = networkRestrictedToken(['198.51.100.10']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeader('X-Forwarded-For', '198.51.100.10')
        ->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/application/v1/isos')
        ->assertOk();
});

it('stores normalized network restrictions when creating a token', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)->withSession(confirmedSession())->postJson('/api/admin/tokens', [
        'name' => 'deploy-bot',
        'allowed_networks' => [' 198.51.100.10 ', '2001:db8::/48', '198.51.100.10'],
    ])->assertSuccessful()
        ->assertJsonPath('data.allowed_networks', ['198.51.100.10', '2001:db8::/48']);

    expect(PersonalAccessToken::query()->latest('id')->firstOrFail()->allowed_networks)
        ->toBe(['198.51.100.10', '2001:db8::/48']);
});

it('rejects invalid addresses and CIDR ranges when creating a token', function (string $rule): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)->withSession(confirmedSession())->postJson('/api/admin/tokens', [
        'name' => 'bad-network',
        'allowed_networks' => [$rule],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('allowed_networks.0');
})->with([
    'hostname' => 'api.example.test',
    'invalid IPv4' => '999.51.100.10',
    'IPv4 prefix too large' => '198.51.100.0/33',
    'IPv6 prefix too large' => '2001:db8::/129',
    'negative prefix' => '198.51.100.0/-1',
]);

it('applies edited restrictions immediately and can clear them', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $newToken = app(CreateApplicationTokenService::class)
        ->handle($admin, 'rotating-integration', ['isos:read'], ['198.51.100.10']);
    $token = $newToken->accessToken;

    expect($token)->toBeInstanceOf(PersonalAccessToken::class);
    callApplicationFrom($newToken->plainTextToken, '198.51.100.10')->assertOk();

    $this->actingAs($admin)->withSession(confirmedSession())->putJson("/api/admin/tokens/{$token->id}", [
        'allowed_networks' => ['203.0.113.0/24'],
    ])->assertOk()
        ->assertJsonPath('data.allowed_networks', ['203.0.113.0/24']);

    // The next request must resolve the bearer token, not the admin session used for the edit.
    Auth::guard('web')->logout();
    Auth::forgetGuards();
    callApplicationFrom($newToken->plainTextToken, '198.51.100.10')->assertForbidden();
    callApplicationFrom($newToken->plainTextToken, '203.0.113.42')->assertOk();

    $this->actingAs($admin)->withSession(confirmedSession())->putJson("/api/admin/tokens/{$token->id}", [
        'allowed_networks' => [],
    ])->assertOk()
        ->assertJsonPath('data.allowed_networks', []);

    Auth::guard('web')->logout();
    Auth::forgetGuards();
    callApplicationFrom($newToken->plainTextToken, '192.0.2.200')->assertOk();
});

it('does not allow the admin token endpoint to edit an account PAT', function (): void {
    $admin = User::factory()->create(['is_root_admin' => true]);
    $accountToken = app(CreateAccountTokenService::class)->handle($admin, 'account');

    expect($accountToken->accessToken)
        ->toBeInstanceOf(PersonalAccessToken::class)
        ->type->toBe(ApiKeyType::ACCOUNT);

    $this->actingAs($admin)->withSession(confirmedSession())->putJson("/api/admin/tokens/{$accountToken->accessToken->id}", [
        'allowed_networks' => ['198.51.100.10'],
    ])->assertNotFound();
});

it('does not apply application-token network restrictions to account PATs', function (): void {
    $user = User::factory()->create();
    $accountToken = app(CreateAccountTokenService::class)
        ->handle($user, 'account', ['servers:read']);
    $accountToken->accessToken->update(['allowed_networks' => ['198.51.100.10']]);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeader('Authorization', "Bearer {$accountToken->plainTextToken}")
        ->getJson('/api/client/v1/servers')
        ->assertOk();
});

it('refuses a range that allows every address', function (string $network): void {
    $admin = User::factory()->create(['is_root_admin' => true]);

    $this->actingAs($admin)->withSession(confirmedSession())
        ->postJson('/api/admin/tokens', ['name' => 'ci', 'allowed_networks' => ['198.51.100.10', $network]])
        ->assertUnprocessable()
        ->assertJsonPath('errors', [
            'allowed_networks.1' => ['A /0 range allows every address. Leave the list empty to do that.'],
        ]);
})->with(['0.0.0.0/0', '::/0', '10.0.0.0/0', '0.0.0.0/00']);

it('keeps the rate limit on a token saved with a range that allows every address', function (): void {
    config(['convoy.api.rate_limit' => 1]);
    $token = networkRestrictedToken(['198.51.100.10', '0.0.0.0/0']);

    callApplicationFrom($token, '203.0.113.10')->assertOk();
    callApplicationFrom($token, '203.0.113.10')->assertTooManyRequests();
});
