<?php

namespace App\Support;

/**
 * MAC addresses in the form Proxmox writes them: uppercase, colon-separated.
 *
 * Proxmox generates `BC:24:11:87:BF:59` and only accepts colons, while
 * Laravel's `mac_address` rule also lets `bc-24-11-87-bf-59` and
 * `bc24.1187.bf59` through. The database keeps them as `macaddr`, which
 * prints lowercase, so the panel hands every MAC out in this one form: it can
 * be passed to Proxmox as is and compared with what Proxmox returns.
 */
class MacAddress
{
    /** Whether a `macaddr` column would accept this, so it can be queried with it. */
    public static function isValid(?string $mac): bool
    {
        return $mac !== null && filter_var(trim($mac), FILTER_VALIDATE_MAC) !== false;
    }

    public static function normalize(?string $mac): ?string
    {
        if ($mac === null || trim($mac) === '') {
            return null;
        }

        $hex = preg_replace('/[^0-9a-f]/i', '', $mac);

        // Not a MAC: leave it for validation to reject rather than mangle it.
        if (strlen($hex) !== 12) {
            return strtoupper(trim($mac));
        }

        return strtoupper(implode(':', str_split($hex, 2)));
    }

    /**
     * Whether two MACs name the same address. Proxmox compares them as
     * strings, so a NIC rewritten only to change case is unplugged and
     * plugged back in on a running guest.
     */
    public static function same(?string $a, ?string $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }
}
