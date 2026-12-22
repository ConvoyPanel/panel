<?php

namespace App\Auth;

use Illuminate\Contracts\Cache\Repository;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;

/**
 * Checks authenticator codes, and accepts each one once.
 *
 * Fortify remembers a used code for a minute per step of the window, which is less than the three
 * steps (90 seconds) a code is good for at one step either side, and two requests that arrive
 * together both pass before either is remembered. Here the first request to claim a secret's time
 * step gets it, and the claim lasts as long as the code could be accepted.
 */
class AuthenticatorCodes extends TwoFactorAuthenticationProvider
{
    public function __construct(Google2FA $engine, private readonly Repository $claims)
    {
        parent::__construct($engine, $claims);
    }

    /**
     * @param  string  $secret
     * @param  string  $code
     */
    public function verify(#[\SensitiveParameter] $secret, #[\SensitiveParameter] $code): bool
    {
        $window = (int) config('fortify-options.two-factor-authentication.window', 1);

        // With an earlier step given, the engine answers with the step the code belongs to.
        $step = $this->engine->verifyKeyNewer($secret, $code, 0, $window);

        if (! is_int($step)) {
            return false;
        }

        return $this->claims->add(
            'authenticator-code:'.hash('sha256', $secret.'|'.$step),
            true,
            (2 * $window + 2) * $this->engine->getKeyRegeneration(),
        );
    }
}
