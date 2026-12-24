<?php

namespace App\Actions\Auth;

use App\Models\Passkey;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Leaves an account with only its password, for somebody who lost what the second step asks for.
 */
class TurnOffSecondFactor
{
    public function __construct(private DisableAuthenticator $disableAuthenticator) {}

    /** @return Collection<int, Passkey> the passkeys that were removed */
    public function __invoke(User $user): Collection
    {
        return DB::transaction(function () use ($user) {
            // A passkey counts as a second factor, and also signs in on its own.
            $passkeys = $user->passkeys()->get();
            $user->passkeys()->delete();
            ($this->disableAuthenticator)($user);
            $user->forceFill(['two_factor_recovery_codes' => null])->save();

            return $passkeys;
        });
    }
}
