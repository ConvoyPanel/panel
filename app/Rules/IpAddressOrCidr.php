<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class IpAddressOrCidr implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->isValid($value)) {
            $fail(__('The :attribute field must be a valid IPv4 or IPv6 address or CIDR range.'));

            return;
        }

        // Not a restriction, though it would count as one: the token would skip the rate limit
        // and be listed as limited to some addresses.
        if (self::coversEverything($value)) {
            $fail(__('A /0 range allows every address. Leave the list empty to do that.'));
        }
    }

    public static function coversEverything(string $value): bool
    {
        return preg_match('#/0+$#D', trim($value)) === 1;
    }

    private function isValid(string $value): bool
    {
        $parts = explode('/', trim($value));

        if (count($parts) === 1) {
            return filter_var($parts[0], FILTER_VALIDATE_IP) !== false;
        }

        if (count($parts) !== 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }

        [$address, $prefix] = $parts;

        if ($prefix === '' || ! ctype_digit($prefix)) {
            return false;
        }

        $maximum = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        return (int) $prefix <= $maximum;
    }
}
