<?php

namespace App\Support;

/** What the panel's own network can do. */
final class PanelNetwork
{
    /**
     * Whether the panel has an IPv6 address that reaches further than its own
     * host. Docker gives containers none unless it is told to.
     */
    public static function hasIpv6(?string $addresses = null): bool
    {
        $addresses ??= (string) @file_get_contents('/proc/net/if_inet6');

        // Address, interface, prefix length, scope (00 is global), flags, name.
        return preg_match('/^[0-9a-f]{32} \S+ \S+ 00 /m', $addresses) === 1;
    }
}
