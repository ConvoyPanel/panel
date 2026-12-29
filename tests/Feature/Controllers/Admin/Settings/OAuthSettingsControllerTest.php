<?php

use App\Enums\Audit\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Auth\OAuthAuthenticationService;
use App\Settings\OAuthSettings;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->admin = User::factory()->create(['is_root_admin' => true]);
});

/** @param  array<string, array<string, mixed>>  $providers */
function oauthPayload(array $providers = [], array $extra = []): array
{
    $base = ['enabled' => false, 'client_id' => '', 'trust_email' => false];

    return [
        'registration' => false,
        'providers' => [
            'google' => ($providers['google'] ?? []) + $base,
            'github' => ($providers['github'] ?? []) + $base,
            'gitlab' => ($providers['gitlab'] ?? []) + $base,
            'oidc' => ($providers['oidc'] ?? []) + $base,
        ],
        ...$extra,
    ];
}

it('turns a provider on for sign-in, and never sends its secret back', function (): void {
    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload([
            'github' => ['enabled' => true, 'client_id' => 'gh-id', 'client_secret' => 'gh-secret'],
        ]))
        ->assertOk()
        ->assertJsonPath('data.providers.github.enabled', true)
        ->assertJsonPath('data.providers.github.client_id', 'gh-id')
        ->assertJsonPath('data.providers.github.client_secret_set', true)
        ->assertJsonMissing(['gh-secret']);

    expect(app(OAuthSettings::class)->github_client_secret)->toBe('gh-secret')
        ->and(app(OAuthAuthenticationService::class)->enabledProviders())->toBe(['github' => 'GitHub'])
        ->and(config('services.github.client_secret'))->toBe('gh-secret');

    $log = AuditLog::query()->forEvent(AuditEvent::ADMIN_SETTINGS_OAUTH_UPDATED)->sole();
    expect($log->properties['changed'])->toContain('github_client_secret')
        ->and(json_encode($log->properties))->not->toContain('gh-secret');
});

it('keeps the stored secret when the form leaves it out', function (): void {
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
        ->assertJsonPath('data.providers.google.client_secret_set', false);
});

it('needs an issuer or all three endpoints for OpenID Connect', function (): void {
    $oidc = ['oidc' => ['enabled' => true, 'client_id' => 'id', 'client_secret' => 'secret']];

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload($oidc))
        ->assertJsonValidationErrors(['oidc_base_url' => 'Enter the issuer URL, or all three endpoints.']);

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload(['oidc' => [...$oidc['oidc'], 'label' => 'Company SSO']], [
            'oidc_base_url' => 'https://sso.example.com/realms/main',
        ]))
        ->assertOk()
        ->assertJsonPath('data.providers.oidc.label', 'Company SSO');

    expect(app(OAuthAuthenticationService::class)->enabledProviders())->toBe(['oidc' => 'Company SSO'])
        ->and(config('services.oidc.base_url'))->toBe('https://sso.example.com/realms/main');
});

it('trusts email addresses per provider', function (): void {
    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', oauthPayload([
            'gitlab' => ['enabled' => true, 'client_id' => 'gl-id', 'client_secret' => 'gl-secret', 'trust_email' => true],
        ]))
        ->assertOk()
        ->assertJsonPath('data.providers.gitlab.trust_email', true)
        ->assertJsonPath('data.providers.google.trust_email', false);

    expect(app(OAuthSettings::class)->gitlab_trust_email)->toBeTrue()
        ->and(app(OAuthSettings::class)->google_trust_email)->toBeFalse()
        ->and(config('oauth.providers.gitlab.trust_email'))->toBeTrue()
        ->and(config('oauth.providers.google.trust_email'))->toBeFalse();

    $payload = oauthPayload();
    unset($payload['providers']['google']['trust_email']);

    $this->actingAs($this->admin)
        ->putJson('/api/admin/settings/oauth', $payload)
        ->assertJsonValidationErrors(['providers.google.trust_email']);
});

it('turns email trust off for every provider on upgrade, whatever the old switch said', function (): void {
    $migration = require database_path('settings/2026_12_18_130000_move_oauth_email_trust_to_providers.php');

    // The panel as alpha.4 left it: one switch, on.
    $migration->down();
    DB::table('settings')
        ->where('group', 'oauth')
        ->where('name', 'link_by_verified_email')
        ->update(['payload' => json_encode(true)]);

    $migration->up();
    app()->forgetInstance(OAuthSettings::class);

    $settings = app(OAuthSettings::class);

    foreach (OAuthSettings::PROVIDERS as $provider) {
        expect($settings->{"{$provider}_trust_email"})->toBeFalse();
    }

    expect(DB::table('settings')->where('group', 'oauth')->where('name', 'link_by_verified_email')->exists())->toBeFalse();
});
