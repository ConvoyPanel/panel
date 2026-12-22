<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses the characters that change the direction of the text after them: the embeddings
 * and overrides (U+202A to U+202E) and the isolates (U+2066 to U+2069).
 *
 * They're invisible. A name with an override in it reverses itself and whatever a page prints
 * after it, so one server can be made to read as another in a list or an audit entry. A name
 * in Arabic or Hebrew doesn't need them: the letters set their own direction.
 *
 * Checked where people type a name, not on the model: a row saved before the rule keeps its
 * name and still saves. Names that come from Proxmox or a sign-in provider aren't checked. The
 * panel isolates names where it prints them next to other text (`<bdi>`, Bidi::isolate()).
 */
class NoBidiControls implements ValidationRule
{
    public const PATTERN = '/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && preg_match(self::PATTERN, $value) === 1) {
            $fail(__('The :attribute can’t contain characters that change text direction (U+202A to U+202E and U+2066 to U+2069).'));
        }
    }
}
