<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Data\Admin\Settings\OAuthSettingsData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Settings\UpdateOAuthSettingsRequest;
use App\Services\Auth\OAuthConfigurator;
use App\Settings\OAuthSettings;

/** Settings → Single sign-on: the providers users can sign in with. */
class OAuthSettingsController
{
    public function show(OAuthSettings $settings): OAuthSettingsData
    {
        return OAuthSettingsData::fromSettings($settings);
    }

    public function update(
        UpdateOAuthSettingsRequest $request,
        OAuthSettings $settings,
        OAuthConfigurator $configurator,
    ): OAuthSettingsData {
        $before = $settings->toArray();

        $settings->registration = $request->boolean('registration');

        foreach (OAuthSettings::PROVIDERS as $provider) {
            $settings->{"{$provider}_enabled"} = $request->boolean("providers.{$provider}.enabled");
            $settings->{"{$provider}_trust_email"} = $request->boolean("providers.{$provider}.trust_email");
            $settings->{"{$provider}_client_id"} = trim((string) $request->input("providers.{$provider}.client_id"));

            if ($request->has("providers.{$provider}.client_secret")) {
                $settings->{"{$provider}_client_secret"} = (string) $request->input("providers.{$provider}.client_secret");
            }

            // No client ID, no secret: one kept for a client that's gone is kept for nothing.
            if ($settings->{"{$provider}_client_id"} === '') {
                $settings->{"{$provider}_client_secret"} = '';
            }
        }

        $settings->oidc_label = trim((string) $request->input('providers.oidc.label')) ?: 'OpenID Connect';

        foreach (['base_url', 'scopes', 'auth_url', 'token_url', 'userinfo_url'] as $field) {
            $settings->{"oidc_{$field}"} = trim((string) $request->input("oidc_{$field}"));
        }

        if ($settings->oidc_scopes === '') {
            $settings->oidc_scopes = 'profile,email';
        }

        $settings->save();

        // Names only: a changed secret is recorded as changed, never its value.
        $changed = collect($settings->toArray())
            ->filter(fn ($value, string $key): bool => $value !== ($before[$key] ?? null))
            ->keys()
            ->values()
            ->all();

        Audit::record(AuditEvent::ADMIN_SETTINGS_OAUTH_UPDATED, properties: ['changed' => $changed]);

        $configurator->apply();

        return OAuthSettingsData::fromSettings($settings);
    }
}
