<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressVersion;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\NetworkInterface;
use App\Models\Node;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * An address an operator typed, as a free row they can give a server.
 *
 * This finds the pool the address belongs to among those the server could reach.
 * {@see BlockAddressService::takeFree()} then finds or writes its row.
 */
class TypedAddressService
{
    public function __construct(
        private AddressReachabilityService $reachability,
        private BlockAddressService $addresses,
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

        return $this->addresses->takeFree($block, $ip, 'ip');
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
            ->filter(fn (AddressBlock $block): bool => $block->version === $version && $block->containsAddress($ip))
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
