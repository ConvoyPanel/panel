<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** A suspended account can't be given a server: it couldn't sign in to use it. */
class OwnerIsNotSuspended implements ValidationRule
{
    /** @param  ?int  $currentOwnerId  Who owns it now, who may stay its owner while suspended. */
    public function __construct(private ?int $currentOwnerId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->currentOwnerId !== null && (int) $value === $this->currentOwnerId) {
            return;
        }

        if (User::query()->whereKey($value)->whereNotNull('suspended_at')->exists()) {
            $fail(__('This account is suspended.'));
        }
    }
}
