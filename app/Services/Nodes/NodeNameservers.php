<?php

namespace App\Services\Nodes;

use App\Models\Node;
use App\Settings\NameserverSettings;
use IPLib\Factory as IPFactory;

/** Which nameservers a server can still use once it is kept off its node and the node's tailnet. */
class NodeNameservers
{
    /** Tailscale's own. Anchor sends what servers ask there to {@see resolver()} while they are blocked. */
    private const TAILSCALE = '100.100.100.100';

    /** Every address in a tailnet. */
    private const TAILNET = ['100.64.0.0/10', 'fd7a:115c:a1e0::/48'];

    public function __construct(private NameserverSettings $settings) {}

    public function isCutOff(Node $node, string $nameserver): bool
    {
        if ($nameserver === self::TAILSCALE) {
            return $this->resolver($node) === null;
        }

        return $this->isBehindNode($node, $nameserver);
    }

    /** The IPv4 nameserver that answers for Tailscale's: the node's own setting, else the panel's. */
    public function resolver(Node $node): ?string
    {
        foreach ([...($node->nameservers ?? []), ...$this->settings->ipv4] as $nameserver) {
            if (
                filter_var($nameserver, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && $nameserver !== self::TAILSCALE
                && ! $this->isBehindNode($node, $nameserver)
            ) {
                return $nameserver;
            }
        }

        return null;
    }

    private function isBehindNode(Node $node, string $nameserver): bool
    {
        $address = IPFactory::parseAddressString($nameserver);

        if ($address === null) {
            return false;
        }

        $isTailnet = collect(self::TAILNET)
            ->contains(fn (string $range): bool => (bool) IPFactory::parseRangeString($range)?->contains($address));

        return $isTailnet || collect($node->network_addresses ?? [])
            ->contains(fn (string $own): bool => IPFactory::parseAddressString($own)?->toString() === $address->toString());
    }
}
