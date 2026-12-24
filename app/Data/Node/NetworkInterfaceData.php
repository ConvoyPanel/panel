<?php

namespace App\Data\Node;

use App\Data\Node\Network\NodeAccessData;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Models\Vlan;
use App\Support\OpenApi\Unwrapped;
use Spatie\LaravelData\Attributes\LoadRelation;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

#[MapInputName(SnakeCaseMapper::class)]
class NetworkInterfaceData extends Data
{
    public function __construct(
        public int $id,
        public int $nodeId,
        public string $name,
        public ?string $description,
        public bool $isVlanAware,
        public ?int $vlanTag,
        /**
         * The tags the bridge lets through, such as `2-4094` or
         * `10,20,100-200`; null when it isn't VLAN-aware.
         */
        public ?string $allowedVlanTags,
        /** Convoy created this bridge as an SDN NAT network. */
        public bool $isManagedNat,
        /** A NAT network Proxmox no longer lists, so no server can use it. */
        public bool $isMissing,
        /** On a NAT network Convoy made: its servers can't reach each other on it. */
        public bool $isIsolated,
        /** Whether automatic placement may pick it. */
        public bool $isPlacementTarget,
        public ?int $portForwardStart,
        public ?int $portForwardEnd,
        public ?int $portForwardLimit,
        public ?string $publicAddress,
        public int $serversCount,
        public int $addressPoolsCount,
        /**
         * The blocks of every address pool attached to this bridge, as CIDRs:
         * IPv4 first, then IPv6. Always present, for the same reason as
         * `vlans`.
         *
         * @var list<string>
         */
        public array $ipRanges,
        /**
         * Every VLAN on this bridge — declared or merely in use — with the
         * servers resolving to each. Always present rather than lazy: the
         * client merges write responses straight into its cached list, so an
         * absent value would blank the tree until the next refetch.
         *
         * @var DataCollection<int, VlanData>
         */
        #[Unwrapped]
        public DataCollection $vlans,
        #[LoadRelation]
        public Lazy|NodeData $node,
        /**
         * Listed from a pool: the VLAN the pool is kept to on this bridge, or
         * null for any VLAN. Null anywhere else.
         */
        public ?int $poolVlanTag = null,
        /** Listed from a pool: the servers here that hold an address of the pool. Null anywhere else. */
        public ?int $poolServersCount = null,
        /** What its servers can reach on the node. Null outside the node's own list. */
        public ?NodeAccessData $nodeAccess = null,
    ) {}

    public static function fromModel(NetworkInterface $interface): self
    {
        return new self(
            id: $interface->id,
            nodeId: $interface->node_id,
            name: $interface->name,
            description: $interface->description,
            isVlanAware: $interface->is_vlan_aware,
            vlanTag: $interface->vlan_tag,
            allowedVlanTags: $interface->allowedVlanTags()?->toString(),
            isManagedNat: $interface->isManagedNat(),
            isMissing: $interface->is_missing ?? false,
            isIsolated: $interface->is_isolated ?? false,
            isPlacementTarget: $interface->is_placement_target ?? true,
            portForwardStart: $interface->port_forward_start,
            portForwardEnd: $interface->port_forward_end,
            portForwardLimit: $interface->port_forward_limit,
            publicAddress: $interface->public_address,
            serversCount: (int) ($interface->servers_count ?? 0),
            addressPoolsCount: (int) ($interface->address_block_groups_count ?? 0),
            ipRanges: self::ipRangesFor($interface),
            // Explicitly unwrapped: returned inside a collection the nested
            // VLANs serialize as a bare array, but returned as a single
            // resource they would pick up the global `data` wrap and arrive as
            // `vlans.data`. The client merges write responses into the list it
            // got from index, so the two shapes have to agree.
            vlans: VlanData::collect(self::vlansFor($interface), DataCollection::class)
                ->withoutWrapping(),
            node: Lazy::whenLoaded(
                'node',
                $interface,
                fn () => NodeData::from($interface->node),
            ),
            poolVlanTag: $interface->pivot?->getAttribute('vlan_tag') === null
                ? null
                : (int) $interface->pivot->getAttribute('vlan_tag'),
            poolServersCount: $interface->getAttribute('pool_servers_count') === null
                ? null
                : (int) $interface->getAttribute('pool_servers_count'),
            nodeAccess: $interface->nodeAccess,
        );
    }

    /**
     * @return list<string>
     */
    private static function ipRangesFor(NetworkInterface $interface): array
    {
        $pools = $interface->relationLoaded('addressBlockGroups')
            ? $interface->addressBlockGroups
            : $interface->addressBlockGroups()->with('addressBlocks')->get();

        return AddressBlock::ranges($pools->flatMap(fn (AddressBlockGroup $pool) => $pool->addressBlocks));
    }

    /**
     * Declared VLANs merged with the tags actually in use, tag-ascending.
     *
     * The two sets overlap but neither contains the other: a trunk can be
     * configured with VLANs nothing sits on yet, and a server can carry a tag
     * that was never declared. Dropping either would make the tree lie.
     *
     * A bridge that isn't VLAN-aware normally has neither. One that Proxmox
     * stopped reporting as VLAN-aware keeps both, and lists them so the
     * servers still on them can be found.
     *
     * @return VlanData[]
     */
    private static function vlansFor(NetworkInterface $interface): array
    {
        $usage = $interface->vlanUsage();
        $declared = $interface->relationLoaded('vlans')
            ? $interface->vlans
            : $interface->vlans()->get();

        return $declared
            ->map(function (Vlan $vlan) use ($interface, $usage) {
                $vlan->servers_count = (int) $usage->get($vlan->tag, 0);
                $vlan->setRelation('networkInterface', $interface);

                return VlanData::from($vlan);
            })
            ->concat(
                $usage->keys()
                    ->diff($declared->pluck('tag'))
                    ->map(fn (int $tag) => VlanData::undeclared(
                        $interface,
                        $tag,
                        $usage->get($tag),
                    )),
            )
            ->sortBy('tag')
            ->values()
            ->all();
    }
}
