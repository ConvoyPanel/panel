<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressVersion;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\AddressBlockGroup;
use App\Models\NetworkInterface;
use App\Services\Nodes\UnmanagedGuestService;
use Illuminate\Support\Facades\DB;

/**
 * How many addresses {@see AddressAllocationService} has left to give a server on a network.
 *
 * It counts what that service would hand out: a generated address that's free, and in a sparse
 * block, whose addresses are made on demand, every one not taken yet. An address held back, or used
 * by a VM outside the panel, is not free.
 */
class AddressAvailabilityService
{
    /** Host bits up to which a sparse block's free addresses are counted. An IPv6 /64 has 64. */
    private const COUNTABLE_HOST_BITS = 32;

    /** @var array<int, ?int> By block id: one pool can serve several VLANs of a node. */
    private array $counted = [];

    public function __construct(private UnmanagedGuestService $unmanagedGuests) {}

    /** @param  ?int  $vlanTag  The server's own tag; the bridge's default stands in for none. */
    public function hasSufficientAddresses(int $networkInterfaceId, int $requestedIpv4, int $requestedIpv6, ?int $vlanTag = null): bool
    {
        $interface = NetworkInterface::query()->with('addressBlockGroups.addressBlocks')->findOrFail($networkInterfaceId);

        return $this->isEnough($this->countFree($interface, $vlanTag), $requestedIpv4, $requestedIpv6);
    }

    /** @param  array{ipv4: int, ipv6: ?int}  $free */
    public function isEnough(array $free, int $ipv4, int $ipv6): bool
    {
        return $free['ipv4'] >= $ipv4 && ($free['ipv6'] === null || $free['ipv6'] >= $ipv6);
    }

    /**
     * The free addresses for a server on this bridge with this tag of its own.
     *
     * @return array{ipv4: int, ipv6: ?int} IPv6 is null when there are too many to count.
     */
    public function countFree(NetworkInterface $interface, ?int $vlanTag): array
    {
        $tag = $interface->effectiveVlanTag($vlanTag);
        $free = ['ipv4' => 0, 'ipv6' => 0];

        $pools = $interface->addressBlockGroups
            ->filter(function (AddressBlockGroup $pool) use ($tag) {
                /** @var ?int $only */
                $only = $pool->getRelationValue('pivot')->vlan_tag;

                return $only === null || (int) $only === $tag;
            });

        foreach ($pools->flatMap(fn (AddressBlockGroup $pool) => $pool->addressBlocks) as $block) {
            $version = $block->version === AddressVersion::IPv4 ? 'ipv4' : 'ipv6';
            $inBlock = $this->freeIn($block);
            $free[$version] = $inBlock === null || $free[$version] === null ? null : $free[$version] + $inBlock;
        }

        // An IPv4 block is at most a /0, which is countable.
        return ['ipv4' => (int) $free['ipv4'], 'ipv6' => $free['ipv6']];
    }

    private function freeIn(AddressBlock $block): ?int
    {
        if (! array_key_exists($block->id, $this->counted)) {
            $this->counted[$block->id] = match (true) {
                ! $block->isSparse() => $this->freeRows($block),
                $block->allocatableHostBits() > self::COUNTABLE_HOST_BITS => null,
                default => max(0, (1 << $block->allocatableHostBits()) - $this->takenUnits($block)),
            };
        }

        return $this->counted[$block->id];
    }

    private function freeRows(AddressBlock $block): int
    {
        return Address::query()
            ->where('address_block_id', $block->id)
            ->where('state', AddressState::Available)
            ->whereRaw('NOT (host(network(set_masklen(ip, ?)))::inet = ANY (?::inet[]))', [
                $block->prefix_length_to,
                '{'.implode(',', $this->unmanagedGuests->unitsUsedIn($block)).'}',
            ])
            ->count();
    }

    /** The units of a sparse block that can't be given out, whether or not they have a row yet. */
    private function takenUnits(AddressBlock $block): int
    {
        return (int) DB::scalar(
            <<<'SQL'
                SELECT count(*) FROM (
                    SELECT host(network(set_masklen(ip, ?)))::inet AS unit
                    FROM addresses WHERE address_block_id = ? AND state <> ?
                    UNION
                    SELECT unnest(?::inet[])
                ) taken
                SQL,
            [
                $block->prefix_length_to,
                $block->id,
                AddressState::Available->value,
                '{'.implode(',', [...$block->systemReservedAddresses(), ...$this->unmanagedGuests->unitsUsedIn($block)]).'}',
            ],
        );
    }
}
