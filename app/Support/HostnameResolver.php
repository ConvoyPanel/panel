<?php

namespace App\Support;

/** Looks a name up the way the panel does when it connects to a node. */
class HostnameResolver
{
    public function resolves(string $host): bool
    {
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return true;
        }

        // The system resolver first: it is the one a connection uses, and it
        // reads /etc/hosts. It has no answer for a name with only an AAAA record.
        if (filter_var(gethostbyname($host), FILTER_VALIDATE_IP)) {
            return true;
        }

        // The error suppression is intentional, see https://bugs.php.net/bug.php?id=73149
        return ! empty(@dns_get_record($host, DNS_AAAA));
    }
}
