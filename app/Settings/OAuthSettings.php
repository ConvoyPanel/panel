<?php

namespace App\Settings;

use App\Auth\PendingOAuthLink;
use App\Services\Auth\OAuthConfigurator;
use Spatie\LaravelSettings\Settings;

/**
 * Sign-in through Google, GitHub, GitLab and a generic OpenID Connect provider.
 *
 * `OAUTH_*` is read once, by the settings migration that created this group. After that the
 * environment isn't consulted for these four providers: {@see OAuthConfigurator} writes these
 * values over `config/oauth.php` and `config/services.php` whenever sign-in is used. A provider
 * an operator added to `config/oauth.php` by hand is left to its config.
 *
 * `<provider>_trust_email` trusts that provider's email addresses: an identity whose verified email
 * matches an account with no link to it signs in to that account, and is linked, without its
 * password or second factor. Off, the account's owner signs in once to link it
 * ({@see PendingOAuthLink}).
 */
class OAuthSettings extends Settings
{
    /** Create an account for an identity that matches no user. */
    public bool $registration = false;

    public bool $google_enabled = false;

    public string $google_client_id = '';

    public string $google_client_secret = '';

    public bool $google_trust_email = false;

    public bool $github_enabled = false;

    public string $github_client_id = '';

    public string $github_client_secret = '';

    public bool $github_trust_email = false;

    public bool $gitlab_enabled = false;

    public string $gitlab_client_id = '';

    public string $gitlab_client_secret = '';

    public bool $gitlab_trust_email = false;

    public bool $oidc_enabled = false;

    /** The sign-in button's text. */
    public string $oidc_label = 'OpenID Connect';

    public string $oidc_client_id = '';

    public string $oidc_client_secret = '';

    public bool $oidc_trust_email = false;

    /** The issuer. The endpoints are discovered from it unless set below. */
    public string $oidc_base_url = '';

    /** Comma-separated. `openid` is always asked for as well. */
    public string $oidc_scopes = 'profile,email';

    public string $oidc_auth_url = '';

    public string $oidc_token_url = '';

    public string $oidc_userinfo_url = '';

    /** The providers this group holds, in the order the settings page shows them. */
    public const PROVIDERS = ['google', 'github', 'gitlab', 'oidc'];

    public static function encrypted(): array
    {
        return ['google_client_secret', 'github_client_secret', 'gitlab_client_secret', 'oidc_client_secret'];
    }

    public static function group(): string
    {
        return 'oauth';
    }
}
