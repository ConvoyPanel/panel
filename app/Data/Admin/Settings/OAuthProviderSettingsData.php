<?php

namespace App\Data\Admin\Settings;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One sign-in provider on Settings → Single sign-on. The client secret is never sent back;
 * `clientSecretSet` says whether one is stored.
 */
#[TypeScript]
class OAuthProviderSettingsData extends Data
{
    public function __construct(
        public string $provider,
        public string $label,
        public bool $enabled,
        public string $clientId,
        public bool $clientSecretSet,
        /** Sign in to the account with the same verified email, and link it, without its password or second factor. */
        public bool $trustEmail,
        /** The redirect URI to register with the provider. */
        public string $callbackUrl,
    ) {}
}
