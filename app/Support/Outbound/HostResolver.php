<?php

namespace App\Support\Outbound;

/** Looks up a host's addresses. A class of its own so tests don't depend on DNS. */
class HostResolver
{
    /** @return list<string> IPv4 addresses first; empty when the name has none. */
    public function resolve(string $host): array
    {
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host) : $host;
        $host = $ascii === false ? $host : $ascii;

        // gethostbynamel() goes through the system resolver, so it also sees /etc/hosts and
        // Docker's names, but it answers with IPv4 alone.
        $ipv4 = gethostbynamel($host) ?: [];
        $ipv6 = array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6');

        return array_values(array_unique([...$ipv4, ...$ipv6]));
    }
}
