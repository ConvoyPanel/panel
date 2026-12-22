<?php

namespace App\Auth;

use App\Http\Middleware\EnforceAccountSuspension;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Whether an account may be used, as far as suspension goes.
 *
 * Consulted where each way into a session starts (password, passkey, OAuth, an SSO link, an
 * invite) so the person gets the reason, and on every API group by
 * {@see EnforceAccountSuspension}, which also covers API keys and any session that was
 * already open.
 */
final class AccountSuspension
{
    public static function permits(?object $user): bool
    {
        return ! $user instanceof User || ! $user->isSuspended();
    }

    public static function message(): string
    {
        return __('This account is suspended.');
    }

    /**
     * Refuse a sign-in for a suspended account, as an error on `$field`.
     *
     * @throws ValidationException
     */
    public static function ensure(?User $user, string $field = 'email'): void
    {
        if (! self::permits($user)) {
            throw ValidationException::withMessages([$field => [self::message()]]);
        }
    }
}
