<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressVersion;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\NetworkInterface;
use App\Models\Node;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * An address an operator typed, as a free row they can give a server.
 *
 * A dense pool has a row for every address once it is generated, but a sparse
 * one (a large IPv4 pool, any IPv6 pool) only stores what it has handed out,
 * so the address someone asks for usually has no row yet. This finds the pool
 * it belongs to and writes the row, free, the way the allocator would have
 * minted it. Nothing is assigned here: the caller assigns it as it would any
 * other free address.
 */
class TypedAddressService
{
    public function __construct(
        private AddressReachabilityService $reachability,
        private ConnectionInterface $connection,
    ) {}

    /**
     * @param  ?NetworkInterface  $interface  The bridge the server's NIC sits on; null for any bridge of the node.
     * @param  ?int  $vlanTag  The server's own tag on that bridge.
     *
     * @throws ValidationException
     */
    public function resolve(string $ip, Node $node, ?NetworkInterface $interface, ?int $vlanTag = null): Address
    {
        $ip = $this->normalize($ip);
        $block = $this->blockFor($ip, $node, $interface, $vlanTag)
            ?? $this->fail($interface !== null
                ? __(":ip isn't in a pool on this network interface.", ['ip' => $ip])
                : __(":ip isn't in a pool on this node.", ['ip' => $ip]));

        // Sparse blocks hand out units: one address, or a sub-block that this
        // address falls in. The row is the unit's, as minting writes it.
        $unit = $block->unitContaining($ip) ?? $this->fail(__(":ip isn't a valid address.", ['ip' => $ip]));

        if (in_array($unit, $block->systemReservedAddresses(), true)) {
            $this->fail(__(":ip is the pool's network, broadcast or gateway address.", ['ip' => $ip]));
        }

        return $this->connection->transaction(function () use ($block, $ip, $unit) {
            // The allocator mints under the same lock, so the two can't both
            // write this unit.
            AddressBlock::query()->whereKey($block->id)->lockForUpdate()->first();

            $address = Address::query()
                ->where('address_block_id', $block->id)
                ->where('ip', $unit)
                ->first()
                ?? Address::query()->create([
                    'address_block_id' => $block->id,
                    'ip' => $unit,
                    'prefix_length' => $block->prefix_length_to,
                    'state' => AddressState::Available,
                ]);

            if ($address->server_id !== null) {
                $this->fail(__(':ip is in use by another server.', ['ip' => $ip]));
            }

            if ($address->state !== AddressState::Available) {
                $this->fail(__(':ip is reserved.', ['ip' => $ip]));
            }

            return $address->load('addressBlock');
        });
    }

    /**
     * The pool holding $ip among those the server could reach. Pools can
     * overlap; the one that already has a row for it wins, then the narrowest.
     */
    private function blockFor(string $ip, Node $node, ?NetworkInterface $interface, ?int $vlanTag): ?AddressBlock
    {
        $version = str_contains($ip, ':') ? AddressVersion::IPv6 : AddressVersion::IPv4;

        /** @var Collection<int, AddressBlock> $blocks */
        $blocks = ($interface !== null
            ? AddressBlock::query()->whereIn('address_block_group_id', $interface->poolsServing($vlanTag)->pluck('address_block_groups.id'))->get()
            : $this->reachability->blocksReachableFrom($node))
            ->filter(fn (AddressBlock $block) => $block->version === $version && $block->containsAddress($ip))
            ->values();

        if ($blocks->count() <= 1) {
            return $blocks->first();
        }

        return $blocks->first(fn (AddressBlock $block) => Address::query()
            ->where('address_block_id', $block->id)
            ->where('ip', $block->unitContaining($ip))
            ->exists())
            ?? $blocks->sortByDesc('prefix_length_from')->first();
    }

    /** The address in the form Postgres prints it, so it compares equal to a stored one. */
    private function normalize(string $ip): string
    {
        // inet_pton() throws on a NUL byte instead of answering false.
        $packed = str_contains($ip, "\0") ? false : @inet_pton(trim($ip));

        if ($packed === false) {
            $this->fail(__(":ip isn't a valid address.", ['ip' => $ip]));
        }

        return (string) inet_ntop($packed);
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['ip' => $message]);
    }
}
