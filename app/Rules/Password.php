<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * What a server's password has to have, however it is set: with a new server, a rebuild or a
 * change. Any symbol counts.
 */
class Password implements ValidationRule
{
    /** @return list<string|ValidationRule> */
    public static function rules(): array
    {
        return ['string', 'max:191', new self, new USKeyboardCharacters];
    }

    /**
     * Determine if the validation rule passes.
     *
     * @param  mixed  $value
     */
    public function validate(string $attribute, $value, Closure $fail): void
    {
        if (! is_string($value) || ! (bool) preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s])(?=.{8,})/s', $value)) {
            $fail(__('validation.password.default'));
        }
    }
}
