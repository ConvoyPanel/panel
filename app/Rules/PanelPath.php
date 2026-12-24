<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A page of the panel, such as `/servers/1a2b3c4d`, for a link to open. Never another site: a
 * browser takes `//host` and `/\host` for one.
 */
final class PanelPath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::matches($value)) {
            $fail(__('Must be a path on this panel, starting with one slash.'));
        }
    }

    public static function matches(mixed $value): bool
    {
        return is_string($value) && preg_match('~^/(?![/\\\\])[^\\\\\x00-\x20\x7F]*$~D', $value) === 1;
    }
}
