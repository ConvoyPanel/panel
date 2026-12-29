<?php

namespace App\Services\Addresses;

use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use Illuminate\Support\Collection;
use IPLib\Factory as IPFactory;
use IPLib\Range\Type as RangeType;

/**
 * Finds the block that already holds addresses of another one, which would give the same address
 * to two servers.
 */
class BlockOverlapService
{
    /**
     * Why a range can't be in the pool, or null. Checked against the pool's own blocks and those of
     * every pool on the same nodes.
     */
    public function refusal(string $baseIp, int $prefix, AddressBlockGroup $pool, ?AddressBlock $except = null): ?string
    {
        $other = $this->find($baseIp, $prefix, $pool, $pool->networkInterfaces()->get(), $except);

        if ($other === null) {
            return null;
        }

        $replace = ['block' => "{$baseIp}/{$prefix}", 'other' => "{$other->base_ip}/{$other->prefix_length_from}", 'pool' => $other->addressBlockGroup->name];

        return $other->address_block_group_id === $pool->id
            ? __(':block overlaps :other, which is already in this pool.', $replace)
            : __(':block overlaps :other in the pool :pool, which is on the same node.', $replace);
    }

    /** Why a new pool on the interface, on that VLAN, can't have the range, or null. */
    public function newPoolRefusal(string $baseIp, int $prefix, NetworkInterface $interface, ?int $vlanTag): ?string
    {
        $other = $this->find($baseIp, $prefix, null, collect([$this->onVlan($interface, $vlanTag)]), null);

        return $other === null ? null : $this->overlapOnNode($baseIp, $prefix, $other);
    }

    /** Why the pool can't be attached to the interface, on that VLAN, or null. */
    public function attachRefusal(AddressBlockGroup $pool, NetworkInterface $interface, ?int $vlanTag): ?string
    {
        $interface = $this->onVlan($interface, $vlanTag);

        foreach ($pool->addressBlocks as $block) {
            $other = $this->find($block->base_ip, $block->prefix_length_from, $pool, collect([$interface]), $block, ownPool: false);

            if ($other !== null) {
                return $this->overlapOnNode($block->base_ip, $block->prefix_length_from, $other);
            }
        }

        return null;
    }

    private function overlapOnNode(string $baseIp, int $prefix, AddressBlock $other): string
    {
        return __(':block overlaps :other in the pool :pool, which is on this node.', [
            'block' => "{$baseIp}/{$prefix}",
            'other' => "{$other->base_ip}/{$other->prefix_length_from}",
            'pool' => $other->addressBlockGroup->name,
        ]);
    }

    /** The interface as a pool attached to it for that VLAN has it. */
    private function onVlan(NetworkInterface $interface, ?int $vlanTag): NetworkInterface
    {
        return $interface->replicate()
            ->forceFill(['id' => $interface->id])
            ->setRelation('pivot', (object) ['vlan_tag' => $vlanTag]);
    }

    /**
     * @param  ?AddressBlockGroup  $pool  null for one that doesn't exist yet
     * @param  Collection<int, NetworkInterface>  $interfaces  what the pool is attached to, with its VLAN on each
     */
    private function find(string $baseIp, int $prefix, ?AddressBlockGroup $pool, Collection $interfaces, ?AddressBlock $except, bool $ownPool = true): ?AddressBlock
    {
        $reused = $this->isReused($baseIp, $prefix);

        return AddressBlock::query()
            ->with('addressBlockGroup.networkInterfaces')
            ->whereRaw('set_masklen(base_ip, prefix_length_from) && set_masklen(?::inet, ?::integer)', [$baseIp, $prefix])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->where(fn ($query) => $query
                ->when($ownPool && $pool !== null, fn ($query) => $query->where('address_block_group_id', $pool->id))
                ->orWhere(fn ($query) => $query
                    ->when($pool !== null, fn ($query) => $query->where('address_block_group_id', '!=', $pool->id))
                    ->whereHas('addressBlockGroup.networkInterfaces', fn ($query) => $query->whereIn('node_id', $interfaces->pluck('node_id')))))
            ->orderBy('id')
            ->get()
            ->first(fn (AddressBlock $other): bool => $other->address_block_group_id === $pool?->id
                || ! $reused
                || $other->addressBlockGroup->belongsToNatNetwork()
                || $this->shareNetwork($interfaces, $other->addressBlockGroup->networkInterfaces));
    }

    /** A private range is often used again on another bridge or VLAN of the same node. */
    private function isReused(string $baseIp, int $prefix): bool
    {
        $type = IPFactory::parseRangeString("{$baseIp}/{$prefix}")?->getRangeType();

        return in_array($type, [RangeType::T_PRIVATENETWORK, RangeType::T_CGNAT], true);
    }

    /**
     * Whether two pools serve the same VLAN of the same bridge. One without a VLAN serves them all.
     *
     * @param  Collection<int, NetworkInterface>  $ours
     * @param  Collection<int, NetworkInterface>  $theirs
     */
    private function shareNetwork(Collection $ours, Collection $theirs): bool
    {
        return $ours->contains(fn (NetworkInterface $a) => $theirs->contains(
            fn (NetworkInterface $b): bool => $a->id === $b->id
                && ($a->pivot->vlan_tag === null || $b->pivot->vlan_tag === null || $a->pivot->vlan_tag === $b->pivot->vlan_tag),
        ));
    }
}
