<?php

namespace App\Support;

use IPLib\Factory as IPFactory;

/**
 * IP addresses in their shortest form, so an address typed another way (an
 * IPv6 written out in full, say) compares equal to the one the database holds.
 */
class IpAddress
{
    /** The address in its shortest form. Anything else is returned as is, for validation to refuse. */
    public static function normalize(mixed $ip): mixed
    {
        if (! is_string($ip)) {
            return $ip;
        }

        return IPFactory::parseAddressString($ip)?->toString() ?? $ip;
    }

    /** Whether two values name the same address, however each is written. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }
}
