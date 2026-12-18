<?php

namespace App\Auth;

use App\Models\User;
use App\Services\Auth\OAuthAuthenticationService;
use Illuminate\Contracts\Session\Session;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
use Laravel\Socialite\Two\User as SocialiteUser;

/**
 * A provider identity waiting for its account's owner to sign in, so that it can be linked.
 *
 * An OAuth sign-in whose verified email matches an account it isn't linked to doesn't sign in,
 * unless the provider's email addresses are trusted: the email shows the identity holds the
 * address at the provider, not that it is the account's owner. The identity is held here, in this
 * browser's session, and the login page asks for the account's normal sign-in: the password and
 * its second factor, or a passkey. Only a sign-in to the account the email matched links it.
 *
 * Bound to the provider, the identity's subject and that one account. Any completed sign-in uses
 * it up, linked or not, so signing in to another account drops it. It also lapses after
 * {@see self::LIFETIME}, and signing out invalidates the session it is in.
 */
final class PendingOAuthLink
{
    public const SESSION_KEY = 'auth.oauth_pending_link';

    /** How long the identity waits for the sign-in, in seconds. */
    public const LIFETIME = 600;

    public static function hold(Session $session, User $user, string $provider, SocialiteUserContract $identity): void
    {
        $session->put(self::SESSION_KEY, [
            'user_id' => $user->id,
            'provider' => $provider,
            'provider_id' => (string) $identity->getId(),
            'name' => $identity->getName(),
            'email' => $identity->getEmail(),
            'expires_at' => now()->addSeconds(self::LIFETIME)->timestamp,
        ]);
    }

    public static function forget(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
    }

    /**
     * Called once `$user` has signed in: links the held identity if this is the account it was
     * held for, and clears it either way.
     */
    public static function complete(Session $session, User $user): void
    {
        $pending = $session->pull(self::SESSION_KEY);

        if (! is_array($pending)
            || (int) ($pending['expires_at'] ?? 0) <= now()->timestamp
            || (int) ($pending['user_id'] ?? 0) !== $user->id) {
            return;
        }

        $identity = (new SocialiteUser)->map([
            'id' => (string) $pending['provider_id'],
            'name' => $pending['name'] ?? null,
            'email' => $pending['email'] ?? null,
        ]);

        app(OAuthAuthenticationService::class)->linkAfterSignIn($user, (string) $pending['provider'], $identity);
    }
}
