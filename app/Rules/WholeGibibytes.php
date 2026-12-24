<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A disk's size: bytes that make a whole number of GiB, at least one.
 *
 * Proxmox makes a disk in whole GiB, so any other size would be stored as something the disk isn't.
 * It also catches a size sent in GiB or MiB by mistake.
 */
final class WholeGibibytes implements ValidationRule
{
    public const GIB = 1024 ** 3;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::matches($value)) {
            $fail(self::message());
        }
    }

    public static function matches(mixed $value): bool
    {
        $bytes = filter_var($value, FILTER_VALIDATE_INT);

        return $bytes !== false && $bytes >= self::GIB && $bytes % self::GIB === 0;
    }

    public static function message(): string
    {
        return __('Must be a whole number of GiB, at least 1. 1 GiB is 1073741824 bytes.');
    }
}
