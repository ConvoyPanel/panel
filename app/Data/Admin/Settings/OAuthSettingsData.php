<?php

namespace App\Data\Admin\Settings;

use App\Settings\OAuthSettings;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class OAuthSettingsData extends Data
{
    public function __construct(
        public bool $registration,
        public bool $linkByVerifiedEmail,
        // One property per provider rather than a list: a nested list comes back wrapped in
        // its own `data` key.
        public OAuthProviderSettingsData $google,
        public OAuthProviderSettingsData $github,
        public OAuthProviderSettingsData $gitlab,
        public OAuthProviderSettingsData $oidc,
        public string $oidcBaseUrl,
        public string $oidcScopes,
        public string $oidcAuthUrl,
        public string $oidcTokenUrl,
        public string $oidcUserinfoUrl,
    ) {}

    public static function fromSettings(OAuthSettings $settings): self
    {
        $labels = ['google' => 'Google', 'github' => 'GitHub', 'gitlab' => 'GitLab', 'oidc' => $settings->oidc_label];

        $provider = fn (string $provider) => new OAuthProviderSettingsData(
            provider: $provider,
            label: $labels[$provider],
            enabled: $settings->{"{$provider}_enabled"},
            clientId: $settings->{"{$provider}_client_id"},
            clientSecretSet: $settings->{"{$provider}_client_secret"} !== '',
            callbackUrl: url((string) config("services.{$provider}.redirect", "/api/auth/oauth/{$provider}/callback")),
        );

        return new self(
            registration: $settings->registration,
            linkByVerifiedEmail: $settings->link_by_verified_email,
            google: $provider('google'),
            github: $provider('github'),
            gitlab: $provider('gitlab'),
            oidc: $provider('oidc'),
            oidcBaseUrl: $settings->oidc_base_url,
            oidcScopes: $settings->oidc_scopes,
            oidcAuthUrl: $settings->oidc_auth_url,
            oidcTokenUrl: $settings->oidc_token_url,
            oidcUserinfoUrl: $settings->oidc_userinfo_url,
        );
    }
}
