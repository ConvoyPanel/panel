<?php

namespace App\Data\Admin\Settings;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class OAuthProvidersSettingsData extends Data
{
    public function __construct(
        public OAuthProviderSettingsData $google,
        public OAuthProviderSettingsData $github,
        public OAuthProviderSettingsData $gitlab,
        public OAuthProviderSettingsData $oidc,
    ) {}
}
