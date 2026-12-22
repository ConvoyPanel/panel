<?php

namespace App\Auth;

use App\Actions\Auth\RedirectIfSecondFactorAuthenticatable;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

/**
 * Hands a sign-in that proved its first factor some other way than the password form (an invite,
 * a single sign-on provider) to the second-factor challenge, leaving in the session what
 * {@see RedirectIfSecondFactorAuthenticatable} leaves for it.
 */
final class SecondFactorChallenge
{
    /** The page that asks for the second factor. */
    public const PATH = '/auth/login/authenticator';

    public static function start(Session $session, User $user): void
    {
        $session->put(['login.id' => $user->getKey(), 'login.remember' => false]);

        TwoFactorAuthenticationChallenged::dispatch($user);
    }
}
