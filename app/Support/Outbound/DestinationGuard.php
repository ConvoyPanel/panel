<?php

namespace App\Support\Outbound;

use App\Exceptions\Outbound\BlockedDestinationException;
use App\Exceptions\Outbound\UnresolvedHostException;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Keeps URLs an admin or an integration gives the panel off the networks behind it.
 *
 * The panel, and the nodes that fetch for it, can reach more than whoever supplies the URL: the
 * Docker network, the tailnet, the node's own loopback, a cloud provider's metadata address. A
 * URL may therefore only lead to a public address, unless the operator lists the host or network
 * in OUTBOUND_ALLOWED_HOSTS.
 */
class DestinationGuard
{
    /** Everything in IPv4 that isn't a public unicast address (IANA's special-purpose registry). */
    private const BLOCKED_IPV4 = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10', // carrier NAT, and Tailscale
        '127.0.0.0/8',
        '169.254.0.0/16', // link-local, and cloud metadata
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.88.99.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
    ];

    /** The only IPv6 range with public addresses in it. Loopback, ULA, link-local and NAT64 fall outside. */
    private const PUBLIC_IPV6 = '2000::/3';

    /** Parts of it that carry an IPv4 address inside, or are never assigned. */
    private const BLOCKED_IPV6 = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    public function __construct(private HostResolver $resolver) {}

    /**
     * The address a request to `$url` may connect to. Connecting to it, rather than looking the
     * name up again, is what stops a name that answers differently the second time. Null when the
     * operator allowed the host by name, wherever that leads.
     *
     * @throws BlockedDestinationException
     * @throws UnresolvedHostException
     */
    public function addressFor(string $url): ?string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        if ($this->isAllowedName($host)) {
            return null;
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : $this->resolver->resolve($host);

        if ($addresses === []) {
            throw new UnresolvedHostException($host);
        }

        return Arr::first($addresses, $this->isAllowedAddress(...))
            ?? throw new BlockedDestinationException($host);
    }

    private function isAllowedAddress(string $address): bool
    {
        if (self::isPublic($address)) {
            return true;
        }

        // Only the ones of its own family: IpUtils doesn't check that they match.
        $family = str_contains($address, ':') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        $networks = array_filter($this->allowlist(), fn (string $entry): bool => filter_var(
            explode('/', $entry)[0],
            FILTER_VALIDATE_IP,
            $family,
        ) !== false);

        return $networks !== [] && IpUtils::checkIp($address, $networks);
    }

    private function isAllowedName(string $host): bool
    {
        return $host !== ''
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && in_array(mb_strtolower($host), $this->allowlist(), true);
    }

    private static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! IpUtils::checkIp($address, self::BLOCKED_IPV4);
        }

        return IpUtils::checkIp($address, self::PUBLIC_IPV6)
            && ! IpUtils::checkIp($address, self::BLOCKED_IPV6);
    }

    /** @return list<string> */
    private function allowlist(): array
    {
        return array_values(array_filter(array_map(
            fn (string $entry): string => mb_strtolower(trim($entry)),
            explode(',', (string) config('convoy.outbound.allowed_hosts')),
        )));
    }
}
