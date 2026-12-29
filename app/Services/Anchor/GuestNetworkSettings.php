<?php

namespace App\Services\Anchor;

use App\Models\NetworkInterface;
use App\Models\Node;
use App\Services\Nodes\NodeChangePause;
use App\Services\Nodes\NodeNameservers;
use Illuminate\Support\Collection;

/**
 * What an agent keeps the servers on its bridges from reaching, as a heartbeat
 * reply carries it.
 */
class GuestNetworkSettings
{
    /** An agent that reports this takes `guest_networks` in a heartbeat reply. */
    public const CAPABILITY = 'networking.guest_networks';

    /** Also takes `isolate_guests`: servers on a bridge can't reach each other by way of the node. */
    public const ISOLATION_CAPABILITY = 'networking.guest_networks.isolate';

    /** Also takes `block_tunnels`: what it does for a tailnet, for WireGuard, ZeroTier and the like. */
    public const TUNNELS_CAPABILITY = 'networking.guest_networks.tunnels';

    /** The agent refuses a longer list. */
    private const MAX_NETWORKS = 256;

    public function __construct(private NodeNameservers $nameservers, private NodeChangePause $pause) {}

    /**
     * Null when there is nothing to say: the agent can't do it, the node has nothing to block
     * or fix and the agent doesn't report anything from before, or changes to nodes are paused.
     *
     * @return array{revision: string, resolver?: string, zone_firewall_bridges: bool, networks: list<array{bridge: string, block_node: bool, block_tailscale: bool, allow: list<string>, isolate_guests?: bool, block_tunnels?: bool}>}|null
     */
    public function for(Node $node): ?array
    {
        // The agent leaves its networks as they are.
        if (! $node->anchorCan(self::CAPABILITY) || $this->pause->isActive()) {
            return null;
        }

        $interfaces = $node->networkInterfaces()->orderBy('name')->get();
        $canIsolate = $node->anchorCan(self::ISOLATION_CAPABILITY);
        $networks = $interfaces
            ->filter(fn (NetworkInterface $interface): bool => $interface->is_node_blocked || ($canIsolate && $interface->is_isolated))
            ->flatMap(fn (NetworkInterface $interface): array => $this->networks($node, $interface))
            ->unique('bridge')
            ->take(self::MAX_NETWORKS)
            ->values()
            ->all();
        $needsZones = $this->hasBridgesOfItsOwn($interfaces);

        // An empty list lifts the blocks of an agent that still has some.
        if ($networks === [] && ! $needsZones && $node->agent_guest_networks === null) {
            return null;
        }

        $resolver = $interfaces->contains('is_node_blocked', true) ? $this->nameservers->resolver($node) : null;
        $settings = [
            ...($resolver !== null ? ['resolver' => $resolver] : []),
            'zone_firewall_bridges' => $needsZones,
            'networks' => $networks,
        ];

        return ['revision' => substr(hash('sha256', (string) json_encode($settings)), 0, 16), ...$settings];
    }

    /** @return list<array{bridge: string, block_node: bool, block_tailscale: bool, allow: list<string>, isolate_guests?: bool, block_tunnels?: bool}> */
    private function networks(Node $node, NetworkInterface $interface): array
    {
        $isBlocked = $interface->is_node_blocked;

        return array_map(fn (string $bridge): array => [
            'bridge' => $bridge,
            'block_node' => $isBlocked,
            'block_tailscale' => $isBlocked,
            'allow' => $isBlocked ? ($interface->node_access_allowed ?? []) : [],
            // Proxmox keeps the ports of a separated network apart, but the node would still route
            // from one server to the other.
            ...($node->anchorCan(self::ISOLATION_CAPABILITY) ? ['isolate_guests' => $interface->is_isolated] : []),
            ...($node->anchorCan(self::TUNNELS_CAPABILITY) ? ['block_tunnels' => $isBlocked] : []),
        ], $interface->node_interfaces ?: [$interface->name]);
    }

    /**
     * Whether the node routes for a bridge the admin made. With the firewall on, the NAT rule of
     * such a bridge misses a server's packets unless its Anchor tracks them apart. Proxmox adds
     * that rule itself for the networks it makes.
     *
     * @param  Collection<int, NetworkInterface>  $interfaces
     */
    private function hasBridgesOfItsOwn(Collection $interfaces): bool
    {
        return $interfaces->contains(
            fn (NetworkInterface $interface): bool => ! $interface->isManagedNat() && ($interface->node_interfaces ?? []) !== [],
        );
    }
}
