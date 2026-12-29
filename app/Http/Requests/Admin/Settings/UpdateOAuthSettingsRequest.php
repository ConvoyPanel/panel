<?php

namespace App\Http\Requests\Admin\Settings;

use App\Http\Requests\BaseApiRequest;
use App\Rules\NoBidiControls;
use App\Settings\OAuthSettings;
use Illuminate\Validation\Validator;

class UpdateOAuthSettingsRequest extends BaseApiRequest
{
    public function rules(): array
    {
        $rules = [
            'registration' => 'required|boolean',
            'providers' => 'required|array',
            'oidc_base_url' => 'nullable|url|max:255',
            'oidc_scopes' => 'nullable|string|max:255',
            'oidc_auth_url' => 'nullable|url|max:255',
            'oidc_token_url' => 'nullable|url|max:255',
            'oidc_userinfo_url' => 'nullable|url|max:255',
        ];

        foreach (OAuthSettings::PROVIDERS as $provider) {
            $rules["providers.{$provider}"] = 'required|array';
            $rules["providers.{$provider}.enabled"] = 'required|boolean';
            $rules["providers.{$provider}.trust_email"] = 'required|boolean';
            $rules["providers.{$provider}.client_id"] = 'nullable|string|max:255';
            // Left out keeps the stored secret; an empty string clears it.
            $rules["providers.{$provider}.client_secret"] = 'sometimes|nullable|string|max:1024';
        }

        $rules['providers.oidc.label'] = ['nullable', 'string', 'max:40', new NoBidiControls];

        return $rules;
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $settings = app(OAuthSettings::class);

                foreach (OAuthSettings::PROVIDERS as $provider) {
                    if (! $this->boolean("providers.{$provider}.enabled")) {
                        continue;
                    }

                    if (! filled($this->input("providers.{$provider}.client_id"))) {
                        $validator->errors()->add("providers.{$provider}.client_id", __('Enter the client ID to turn this provider on.'));
                    }

                    $secret = $this->has("providers.{$provider}.client_secret")
                        ? $this->input("providers.{$provider}.client_secret")
                        : $settings->{"{$provider}_client_secret"};

                    if (! filled($secret)) {
                        $validator->errors()->add("providers.{$provider}.client_secret", __('Enter the client secret to turn this provider on.'));
                    }
                }

                $endpoints = ['oidc_auth_url', 'oidc_token_url', 'oidc_userinfo_url'];
                $pinned = collect($endpoints)->every(fn (string $field) => filled($this->input($field)));

                if ($this->boolean('providers.oidc.enabled') && ! filled($this->input('oidc_base_url')) && ! $pinned) {
                    $validator->errors()->add('oidc_base_url', __('Enter the issuer URL, or all three endpoints.'));
                }
            },
        ];
    }
}
