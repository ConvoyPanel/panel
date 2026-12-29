<?php

namespace App\Services\Servers;

use App\Data\Server\Placement\ServerNetworkData;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Vlan;
use App\Services\Addresses\AddressAvailabilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The networks a new server can go on: a node's bridges and the VLANs declared on them. */
class ServerNetworkChoices
{
    public function __construct(private AddressAvailabilityService $addresses) {}

    /**
     * In the order placement takes them: the bridges' own networks by age, then the VLANs. A bridge
     * the operator keeps out of placement is only listed when it's the one asked for, beside the
     * others.
     *
     * @return Collection<int, ServerNetworkData>
     */
    public function on(Node $node, int $ipv4Count, int $ipv6Count, ?int $networkInterfaceId = null): Collection
    {
        $interfaces = $node->networkInterfaces()
            ->with(['vlans', 'addressBlockGroups.addressBlocks'])
            ->where('is_missing', false)
            ->where(fn (Builder $query) => $query->where('is_placement_target', true)
                ->when($networkInterfaceId !== null, fn (Builder $query) => $query->orWhere('id', $networkInterfaceId)))
            ->orderBy('id')
            ->get();

        $describe = function (NetworkInterface $interface, ?Vlan $vlan) use ($ipv4Count, $ipv6Count): ServerNetworkData {
            $free = $this->addresses->countFree($interface, $vlan?->tag);
            $default = $interface->effectiveVlanTag(null);

            return new ServerNetworkData(
                networkInterfaceId: $interface->id,
                networkInterfaceName: $interface->name,
                vlanTag: $vlan?->tag,
                effectiveVlanTag: $vlan->tag ?? $default,
                vlanName: ($vlan ?? $interface->vlans->firstWhere('tag', $default))?->name,
                freeIpv4Count: $free['ipv4'],
                freeIpv6Count: $free['ipv6'],
                hasEnough: $this->addresses->isEnough($free, $ipv4Count, $ipv6Count),
            );
        };

        return $interfaces->map(fn (NetworkInterface $interface): ServerNetworkData => $describe($interface, null))
            ->concat($interfaces->flatMap(fn (NetworkInterface $interface) => $interface->vlans
                ->filter(fn (Vlan $vlan): bool => $interface->carriesVlan($vlan->tag) && $vlan->tag !== $interface->vlan_tag)
                ->sortBy('tag')
                ->map(fn (Vlan $vlan): ServerNetworkData => $describe($interface, $vlan))))
            ->values();
    }
}
