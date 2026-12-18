<?php

namespace App\Services\Auth;

use App\Settings\OAuthSettings;
use Illuminate\Support\Facades\Config;

/**
 * Writes the stored sign-in providers over `config/oauth.php` and `config/services.php`, which
 * is what {@see OAuthAuthenticationService} and Socialite read. It runs when that service is
 * resolved, before any Socialite driver is built.
 */
class OAuthConfigurator
{
    public function __construct(private OAuthSettings $settings) {}

    public function apply(): void
    {
        $settings = $this->settings;

        Config::set('oauth.registration', $settings->registration);

        foreach (OAuthSettings::PROVIDERS as $provider) {
            Config::set("oauth.providers.{$provider}.enabled", $settings->{"{$provider}_enabled"});
            Config::set("oauth.providers.{$provider}.trust_email", $settings->{"{$provider}_trust_email"});
            Config::set("services.{$provider}.client_id", $settings->{"{$provider}_client_id"} ?: null);
            Config::set("services.{$provider}.client_secret", $settings->{"{$provider}_client_secret"} ?: null);
        }

        Config::set('oauth.providers.oidc.label', $settings->oidc_label ?: 'OpenID Connect');
        Config::set('services.oidc.base_url', $settings->oidc_base_url ?: null);
        Config::set('services.oidc.scopes', $this->scopes($settings->oidc_scopes));
        Config::set('services.oidc.auth_url', $settings->oidc_auth_url ?: null);
        Config::set('services.oidc.token_url', $settings->oidc_token_url ?: null);
        Config::set('services.oidc.userinfo_url', $settings->oidc_userinfo_url ?: null);
    }

    /** @return list<string> */
    private function scopes(string $scopes): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $scopes))));
    }
}
