<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class USKeyboardCharacters implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! (bool) preg_match('/^[\x20-\x7E]*$/', $value)) {
            $fail(__('validation.us_keyboard_characters'));
        }
    }
}
