<?php

namespace App\Data\Server\Placement;

use Spatie\LaravelData\Data;

/**
 * A network a new server can go on: a bridge, or one of the VLANs declared on it, and the
 * addresses its pools have free.
 */
class ServerNetworkData extends Data
{
    public function __construct(
        public int $networkInterfaceId,
        public string $networkInterfaceName,
        /** What to send as `limits.vlan_tag`: null for the bridge's own network. */
        public ?int $vlanTag,
        /** The VLAN the server ends up on: its own, or the bridge's default. Null is untagged. */
        public ?int $effectiveVlanTag,
        public ?string $vlanName,
        public int $freeIpv4Count,
        /** Null when there are too many to count, as in a /64 that hands out single addresses. */
        public ?int $freeIpv6Count,
        /** Whether it has the addresses the server needs. */
        public bool $hasEnough,
    ) {}
}
