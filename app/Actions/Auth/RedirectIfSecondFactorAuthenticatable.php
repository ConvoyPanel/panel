<?php

namespace App\Actions\Auth;

use App\Auth\AccountSuspension;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\Fortify;

/**
 * Sends a password login through the second-factor challenge when the account
 * has either a confirmed authenticator or a user-verifying passkey.
 */
class RedirectIfSecondFactorAuthenticatable extends RedirectIfTwoFactorAuthenticatable
{
    public function handle($request, $next)
    {
        $user = $this->validateCredentials($request);

        if ($user?->hasEnabledSecondFactor()) {
            // The password was right, so a suspended account can be told why it stops here
            // rather than after a code.
            AccountSuspension::ensure($user, Fortify::username());

            return $this->twoFactorChallengeResponse($request, $user);
        }

        return $next($request);
    }
}
