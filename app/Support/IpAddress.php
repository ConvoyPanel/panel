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

    /** The first address of the network $ip is in, or {@see normalize()} when that can't be told. */
    public static function network(mixed $ip, ?int $prefix): mixed
    {
        $range = is_string($ip) && $prefix !== null && IPFactory::parseAddressString($ip) !== null
            ? IPFactory::parseRangeString("{$ip}/{$prefix}")
            : null;

        return $range?->getStartAddress()->toString() ?? self::normalize($ip);
    }

    /** Whether two values name the same address, however each is written. */
    public static function same(mixed $a, mixed $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    /** The address as a number, or null when it isn't one. GMP, because an IPv6 address doesn't fit in an int. */
    public static function toNumber(string $ip): ?\GMP
    {
        $packed = @inet_pton($ip);

        return $packed === false ? null : gmp_import($packed);
    }

    /** The address for a number, in the form Postgres prints it, or null when it's past the end of the family. */
    public static function fromNumber(\GMP $number, bool $ipv6): ?string
    {
        $width = $ipv6 ? 16 : 4;

        // gmp_export drops leading zero bytes (and returns '' for zero), so pad back to the
        // address width; anything wider has run past the family and is not an address.
        $bytes = gmp_sign($number) < 0 ? '' : str_pad(gmp_export($number), $width, "\0", STR_PAD_LEFT);

        return strlen($bytes) === $width ? (inet_ntop($bytes) ?: null) : null;
    }
}
