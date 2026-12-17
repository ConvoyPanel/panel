<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\OAuthAuthenticationService;
use App\Settings\OAuthSettings;

beforeEach(function () {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
});

/** @param  array<string, array<string, mixed>>  $providers */
function oauthPayload(array $providers = [], array $extra = []): array
{
    $base = ['enabled' => false, 'client_id' => ''];

    return [
        'registration' => false,
        'link_by_verified_email' => true,
        'providers' => [
            'google' => ($providers['google'] ?? []) + $base,
            'github' => ($providers['github'] ?? []) + $base,
            'gitlab' => ($providers['gitlab'] ?? []) + $base,
            'oidc' => ($providers['oidc'] ?? []) + $base,
        ],
        ...$extra,
    ];
}

it('turns a provider on for sign-in, and never sends its secret back', function () {
    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload([
            'github' => ['enabled' => true, 'client_id' => 'gh-id', 'client_secret' => 'gh-secret'],
        ]))
        ->assertOk()
        ->assertJsonPath('data.github.enabled', true)
        ->assertJsonPath('data.github.clientId', 'gh-id')
        ->assertJsonPath('data.github.clientSecretSet', true)
        ->assertJsonMissing(['gh-secret']);

    expect(app(OAuthSettings::class)->github_client_secret)->toBe('gh-secret')
        ->and(app(OAuthAuthenticationService::class)->enabledProviders())->toBe(['github' => 'GitHub'])
        ->and(config('services.github.client_secret'))->toBe('gh-secret');

    $log = AuditLog::query()->forEvent(AuditEvent::ADMIN_SETTINGS_OAUTH_UPDATED)->sole();
    expect($log->properties['changed'])->toContain('github_client_secret')
        ->and(json_encode($log->properties))->not->toContain('gh-secret');
});

it('keeps the stored secret when the form leaves it out', function () {
    oauthSettings(['google_enabled' => true, 'google_client_id' => 'g-id', 'google_client_secret' => 'g-secret']);

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload(['google' => ['enabled' => true, 'client_id' => 'g-id']]))
        ->assertOk();

    expect(app(OAuthSettings::class)->google_client_secret)->toBe('g-secret');

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload(['google' => ['enabled' => true, 'client_id' => 'g-id', 'client_secret' => '']]))
        ->assertJsonValidationErrors(['providers.google.client_secret' => 'Enter the client secret to turn this provider on.']);

    // Clearing the client ID takes the secret with it.
    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload(['google' => ['enabled' => false, 'client_id' => '']]))
        ->assertOk()
        ->assertJsonPath('data.google.clientSecretSet', false);
});

it('needs an issuer or all three endpoints for OpenID Connect', function () {
    $oidc = ['oidc' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']];

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload($oidc))
        ->assertJsonValidationErrors(['oidc_base_url' => 'Enter the issuer URL, or all three endpoints.']);

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload($oidc, [
            'oidc_label' => 'Company SSO',
            'oidc_base_url' => 'https://sso.example.com/realms/main',
        ]))
        ->assertOk()
        ->assertJsonPath('data.oidc.label', 'Company SSO');

    expect(app(OAuthAuthenticationService::class)->enabledProviders())->toBe(['oidc' => 'Company SSO'])
        ->and(config('services.oidc.base_url'))->toBe('https://sso.example.com/realms/main');
});
