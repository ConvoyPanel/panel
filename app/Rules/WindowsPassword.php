<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

use function is_string;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strpbrk;
use function strtolower;

/**
 * What a Windows guest takes as its Administrator password.
 *
 * Neither path that sets it gets around Windows' own policy. cloudbase-init and the QEMU guest
 * agent both call `NetUserSetInfo`, which applies complexity like any admin reset, so a password
 * Windows won't take never applies. Through cloud-init that failure is silent: cloudbase-init logs
 * it at boot and keeps the old password. Hence checking here, before anything is stored.
 */
final class WindowsPassword implements ValidationRule
{
    /** The account cloudbase-init sets (`username=Administrator` in the images' config). */
    public const ACCOUNT = 'Administrator';

    /** The longest password the Windows sign-in screen takes. */
    public const MAX_LENGTH = 127;

    /**
     * The characters a plain YAML scalar can't start with.
     *
     * Proxmox writes a Windows password unhashed and unquoted into the cloud-config user data
     * (`password: <value>`). cloudbase-init ignores that key but still parses the document, and one
     * of these in front, `: ` anywhere, or a trailing `:` makes it unreadable, which also loses the
     * hostname it carries. Found by trying every printable character against PyYAML.
     */
    public const YAML_INDICATORS = '-?:,[]{}#&*!|>\'"%@`';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        // Non-ASCII can't be typed at the console, and PVE base64-encodes the password for the
        // agent with a call that dies on a wide character.
        if (preg_match('/[^\x20-\x7E]/', $value)) {
            $fail(__('Must use only characters on a US keyboard'));

            return;
        }

        if (strlen($value) > self::MAX_LENGTH) {
            $fail(__('Must be at most :max_length characters on Windows', ['max_length' => self::MAX_LENGTH]));

            return;
        }

        // PVE trims the value when it reads the VM config back, so the guest would get a
        // different password than the one typed.
        if ($value[0] === ' ' || str_ends_with($value, ' ')) {
            $fail(__("Can't start or end with a space"));

            return;
        }

        // Windows rejects a password that contains the account name, case-insensitively.
        if (str_contains(strtolower($value), strtolower(self::ACCOUNT))) {
            $fail(__("Can't contain the account name :account", ['account' => self::ACCOUNT]));

            return;
        }

        if ($this->characterClasses($value) < 3) {
            $fail(__('Must have three of these: an uppercase letter, a lowercase letter, a number, a symbol'));

            return;
        }

        if (strpbrk($value[0], self::YAML_INDICATORS) !== false) {
            $fail(__("Can't start with any of these on Windows: :yaml_indicators", ['yaml_indicators' => implode(' ', str_split(self::YAML_INDICATORS))]));

            return;
        }

        if (str_contains($value, ': ') || str_ends_with($value, ':')) {
            $fail(__("Can't end with a colon or have a space after one on Windows"));
        }
    }

    /**
     * How many of Windows' complexity categories the password draws on. A space isn't one of
     * its symbols, and the fifth category, Unicode letters without case, can't occur in ASCII.
     */
    private function characterClasses(string $value): int
    {
        return collect(['/[A-Z]/', '/[a-z]/', '/[0-9]/', '/[^A-Za-z0-9 ]/'])
            ->filter(fn (string $class): bool => preg_match($class, $value) === 1)
            ->count();
    }
}
