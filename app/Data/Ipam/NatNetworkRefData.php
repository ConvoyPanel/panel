<?php

namespace App\Data\Ipam;

use App\Models\NetworkInterface;
use Spatie\LaravelData\Data;

/** The NAT network a pool was made for. */
class NatNetworkRefData extends Data
{
    public function __construct(
        /** The network interface's id. */
        public int $id,
        public string $name,
        public int $nodeId,
        public string $nodeName,
    ) {}

    public static function fromInterface(NetworkInterface $interface): self
    {
        return new self(
            id: $interface->id,
            name: $interface->name,
            nodeId: $interface->node_id,
            nodeName: $interface->node->name,
        );
    }
}
