<?php

namespace App\Services\Anchor;

use App\Models\NetworkInterface;
use App\Models\Node;

/**
 * What an agent keeps the servers on its bridges from reaching, as a heartbeat
 * reply carries it.
 */
class GuestNetworkSettings
{
    /** An agent that reports this takes `guest_networks` in a heartbeat reply. */
    public const CAPABILITY = 'networking.guest_networks';

    /** The agent refuses a longer list. */
    private const MAX_NETWORKS = 256;

    /**
     * Null when there is nothing to say: the agent can't do it, or nothing is
     * blocked and it doesn't report blocks from before.
     *
     * @return array{revision: string, networks: list<array{bridge: string, block_node: bool, block_tailscale: bool}>}|null
     */
    public function for(Node $node): ?array
    {
        if (! $node->anchorCan(self::CAPABILITY)) {
            return null;
        }

        $networks = $node->networkInterfaces()
            ->where(fn ($query) => $query->where('is_node_blocked', true)->orWhere('is_tailnet_blocked', true))
            ->orderBy('name')
            ->limit(self::MAX_NETWORKS)
            ->get()
            ->map(fn (NetworkInterface $interface) => [
                'bridge' => $interface->name,
                'block_node' => $interface->is_node_blocked,
                'block_tailscale' => $interface->is_tailnet_blocked,
            ])
            ->values()
            ->all();

        // An empty list lifts the blocks of an agent that still has some.
        if ($networks === [] && $node->agent_guest_networks === null) {
            return null;
        }

        return [
            'revision' => substr(hash('sha256', (string) json_encode($networks)), 0, 16),
            'networks' => $networks,
        ];
    }
}
