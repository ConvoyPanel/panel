<?php

namespace App\Services\Auth;

use App\Auth\PendingOAuthLink;
use App\Enums\Audit\AuditEvent;
use App\Enums\User\UserType;
use App\Exceptions\Http\Auth\OAuthAccountLinkRequiredException;
use App\Exceptions\Http\Auth\OAuthAccountNotProvisionedException;
use App\Exceptions\Http\Auth\OAuthIdentityAlreadyLinkedException;
use App\Exceptions\Http\Auth\OAuthProviderNotEnabledException;
use App\Facades\Audit;
use App\Models\OAuthConnection;
use App\Models\User;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class OAuthAuthenticationService
{
    /**
     * The Socialite drivers whose returned email is only ever a verified, primary
     * address (so an explicit `email_verified` claim isn't sent). For every other
     * provider we require an explicit truthy `email_verified` in the raw payload
     * before we'll auto-link/provision by email.
     */
    private const IMPLICITLY_VERIFIED_EMAIL_PROVIDERS = ['github', 'gitlab'];

    /**
     * The providers that are both listed in config/oauth.php as enabled AND have a
     * client id configured in config/services.php, keyed by driver with their label.
     *
     * @return array<string, string>
     */
    public function enabledProviders(): array
    {
        $providers = [];

        foreach ((array) config('oauth.providers', []) as $driver => $meta) {
            if ($this->isEnabled($driver)) {
                $providers[$driver] = (string) ($meta['label'] ?? Str::title($driver));
            }
        }

        return $providers;
    }

    /**
     * Assert the driver is a configured, enabled provider, or throw. Callers use this
     * to gate both the redirect and callback endpoints so a disabled/unknown provider
     * never reaches Socialite.
     */
    public function ensureEnabled(string $provider): void
    {
        if (! $this->isEnabled($provider)) {
            throw new OAuthProviderNotEnabledException($provider);
        }
    }

    private function isEnabled(string $provider): bool
    {
        return (bool) config("oauth.providers.{$provider}.enabled")
            && filled(config("services.{$provider}.client_id"));
    }

    /**
     * Resolve the Convoy user a federated sign-in should authenticate as, applying the
     * configured link/registration policy:
     *   1. an existing connection for this provider identity wins outright;
     *   2. otherwise, a *verified* email that matches an existing user links to it and signs in
     *      when the provider's email addresses are trusted, and otherwise asks the user to sign
     *      in to link it ({@see OAuthAccountLinkRequiredException});
     *   3. otherwise, when registration is enabled, provision a new non-admin user;
     *   4. otherwise refuse (the door is closed).
     */
    public function resolveForLogin(string $provider, SocialiteUser $socialiteUser): User
    {
        $connection = $this->findConnection($provider, $socialiteUser);

        if ($connection instanceof OAuthConnection) {
            $this->touchConnection($connection, $socialiteUser);

            /** @var User $user */
            $user = $connection->user;

            return $user;
        }

        if ($this->emailIsVerified($provider, $socialiteUser)) {
            $user = User::query()->where('email', '=', mb_strtolower(trim((string) $socialiteUser->getEmail())))->first();

            if ($user instanceof User) {
                // The email proves the identity holds the address at the provider, not that it is
                // the account's owner, so only a provider trusted with that question signs in on it.
                if (! $this->trustsEmail($provider)) {
                    throw new OAuthAccountLinkRequiredException($user);
                }

                $this->createConnection($user, $provider, $socialiteUser, 'trusted-email');

                return $user;
            }
        }

        if (config('oauth.registration')) {
            return $this->provisionUser($provider, $socialiteUser);
        }

        throw new OAuthAccountNotProvisionedException;
    }

    /**
     * Link a provider identity to an already-authenticated user (the account-settings
     * "Connect" flow). Idempotent for the same user; conflicts if the identity is owned
     * by someone else.
     */
    public function linkToUser(User $user, string $provider, SocialiteUser $socialiteUser, string $method = 'account'): OAuthConnection
    {
        $connection = $this->findConnection($provider, $socialiteUser);

        if ($connection instanceof OAuthConnection) {
            if ($connection->user_id !== $user->id) {
                throw new OAuthIdentityAlreadyLinkedException;
            }

            $this->touchConnection($connection, $socialiteUser);

            return $connection;
        }

        return $this->createConnection($user, $provider, $socialiteUser, $method);
    }

    /**
     * Link the identity a sign-in was held for ({@see PendingOAuthLink}) once its
     * account's owner has signed in. Nothing happens if the provider has been turned off since,
     * or the identity has been linked to another account in the meantime.
     */
    public function linkAfterSignIn(User $user, string $provider, SocialiteUser $socialiteUser): void
    {
        if (! $this->isEnabled($provider)) {
            return;
        }

        try {
            $this->linkToUser($user, $provider, $socialiteUser, 'sign-in');
        } catch (OAuthIdentityAlreadyLinkedException) {
            // Linked elsewhere while this one waited; the sign-in itself stands.
        }
    }

    private function trustsEmail(string $provider): bool
    {
        return (bool) config("oauth.providers.{$provider}.trust_email", false);
    }

    private function findConnection(string $provider, SocialiteUser $socialiteUser): ?OAuthConnection
    {
        return OAuthConnection::query()
            ->where('provider', '=', $provider)
            ->where('provider_id', '=', (string) $socialiteUser->getId())
            ->first();
    }

    /**
     * @param  string  $method  How the link came about, for the audit log: `account` (connected from
     *                          the account page), `sign-in` (linked when the owner signed in),
     *                          `trusted-email` (a trusted provider's email) or `registration`.
     */
    private function createConnection(User $user, string $provider, SocialiteUser $socialiteUser, string $method): OAuthConnection
    {
        $connection = $user->oauthConnections()->create([
            'provider' => $provider,
            'provider_id' => (string) $socialiteUser->getId(),
            'name' => $socialiteUser->getName(),
            'email' => $socialiteUser->getEmail(),
            'last_used_at' => now(),
        ]);

        // A connection is a way into the account that skips its password, so it is recorded like
        // a passkey or an API key. The actor is the account itself: on a sign-in nobody is
        // authenticated yet when it's created.
        Audit::record(
            AuditEvent::ACCOUNT_OAUTH_CONNECTION_CREATED,
            subject: $user,
            properties: ['provider' => $provider, 'method' => $method],
            actor: $user,
        );

        return $connection;
    }

    private function touchConnection(OAuthConnection $connection, SocialiteUser $socialiteUser): void
    {
        $connection->forceFill([
            'name' => $socialiteUser->getName(),
            'email' => $socialiteUser->getEmail(),
            'last_used_at' => now(),
        ])->save();
    }

    private function provisionUser(string $provider, SocialiteUser $socialiteUser): User
    {
        $email = $socialiteUser->getEmail();

        if (! $this->emailIsVerified($provider, $socialiteUser) || blank($email)) {
            // Never auto-create an account from an unverified/absent email — that would let
            // anyone claim a colleague's address at their IdP and land in a fresh Convoy user.
            throw new OAuthAccountNotProvisionedException;
        }

        $user = new User;
        $user->forceFill([
            'name' => $socialiteUser->getName() ?: Str::before($email, '@'),
            'email' => $email,
            // A verified IdP is the credential; the password is a throwaway they never use.
            'password' => Str::random(24).'aA1!',
            // Federated sign-in never confers admin access, and an account created this way is
            // a real customer rather than someone a server was shared with.
            'admin_role_id' => null,
            'type' => UserType::STANDARD,
            'email_verified_at' => now(),
        ])->save();

        $this->createConnection($user, $provider, $socialiteUser, 'registration');

        return $user;
    }

    private function emailIsVerified(string $provider, SocialiteUser $socialiteUser): bool
    {
        if (blank($socialiteUser->getEmail())) {
            return false;
        }

        if (in_array($provider, self::IMPLICITLY_VERIFIED_EMAIL_PROVIDERS, true)) {
            return true;
        }

        $raw = method_exists($socialiteUser, 'getRaw') ? $socialiteUser->getRaw() : [];

        return filter_var($raw['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
