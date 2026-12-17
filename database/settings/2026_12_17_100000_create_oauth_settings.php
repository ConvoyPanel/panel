<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/*
 * Sign-in providers move from OAUTH_* to Settings → Single sign-on. Whatever the environment
 * configured is copied in here, once, so an upgraded panel signs in exactly as it did; after
 * this the environment isn't read for these providers.
 *
 * Guarded per property, as the other settings migrations are: a settings row outlives a schema
 * rollback, and add() throws on one that already exists.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $values = [
            'oauth.registration' => (bool) config('oauth.registration', false),
            'oauth.link_by_verified_email' => (bool) config('oauth.link_by_verified_email', true),
        ];

        foreach (['google', 'github', 'gitlab', 'oidc'] as $provider) {
            $values["oauth.{$provider}_enabled"] = (bool) config("oauth.providers.{$provider}.enabled", false);
            $values["oauth.{$provider}_client_id"] = (string) config("services.{$provider}.client_id", '');
        }

        $values += [
            'oauth.oidc_label' => (string) config('oauth.providers.oidc.label', 'OpenID Connect'),
            'oauth.oidc_base_url' => (string) config('services.oidc.base_url', ''),
            'oauth.oidc_scopes' => implode(',', (array) config('services.oidc.scopes', ['profile', 'email'])),
            'oauth.oidc_auth_url' => (string) config('services.oidc.auth_url', ''),
            'oauth.oidc_token_url' => (string) config('services.oidc.token_url', ''),
            'oauth.oidc_userinfo_url' => (string) config('services.oidc.userinfo_url', ''),
        ];

        foreach ($values as $property => $value) {
            if (! $this->migrator->exists($property)) {
                $this->migrator->add($property, $value);
            }
        }

        foreach (['google', 'github', 'gitlab', 'oidc'] as $provider) {
            if (! $this->migrator->exists("oauth.{$provider}_client_secret")) {
                $this->migrator->addEncrypted("oauth.{$provider}_client_secret", (string) config("services.{$provider}.client_secret", ''));
            }
        }
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('oauth.registration');
        $this->migrator->deleteIfExists('oauth.link_by_verified_email');

        foreach (['google', 'github', 'gitlab', 'oidc'] as $provider) {
            foreach (['enabled', 'client_id', 'client_secret'] as $field) {
                $this->migrator->deleteIfExists("oauth.{$provider}_{$field}");
            }
        }

        foreach (['label', 'base_url', 'scopes', 'auth_url', 'token_url', 'userinfo_url'] as $field) {
            $this->migrator->deleteIfExists("oauth.oidc_{$field}");
        }
    }
};
