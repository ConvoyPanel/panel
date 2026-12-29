<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\Address;
use App\Models\AddressBlock;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Taking addresses out of a block by address rather than by row.
 *
 * A dense block has a row for every address once it is generated, but a sparse one (a large IPv4
 * block, any IPv6 block) only stores what it has handed out, so the address someone picks usually
 * has no row yet. Everything here finds the row or writes it, so callers never have to know which
 * kind of block they are in.
 *
 * All of it works on units: one address, or the sub-block an address falls in.
 */
class BlockAddressService
{
    public function __construct(
        private AddressAllocationService $allocation,
        private ConnectionInterface $connection,
    ) {}

    /**
     * Hold addresses out of the pool. Units that are assigned, already reserved or the panel's own
     * are left alone.
     *
     * @param  list<string>  $units
     * @return list<string> the units that are now reserved and weren't before
     */
    public function reserve(AddressBlock $block, array $units, ?string $note): array
    {
        return $this->connection->transaction(function () use ($block, $units, $note): array {
            $this->lock($block);

            $rows = $this->rowsByUnit($block, $units);
            $system = array_flip($block->systemReservedAddresses());
            $reserved = [];
            $missing = [];
            $free = [];

            foreach ($units as $unit) {
                $held = $rows->get($unit);

                if (isset($system[$unit])
                    || $held?->contains(fn (Address $address): bool => $address->state !== AddressState::Available)) {
                    continue;
                }

                $reserved[] = $unit;

                if ($held === null) {
                    $missing[] = $unit;
                } else {
                    array_push($free, ...$held->modelKeys());
                }
            }

            $attributes = [
                'state' => AddressState::Reserved->value,
                'state_reason' => AddressStateReason::Admin->value,
                'note' => $note,
            ];

            foreach (array_chunk($free, 1000) as $ids) {
                Address::query()->whereKey($ids)->update($attributes);
            }

            foreach (array_chunk($missing, 1000) as $ips) {
                Address::query()->insert(array_map(fn (string $ip): array => [
                    'address_block_id' => $block->id,
                    'ip' => $ip,
                    'prefix_length' => $block->addressPrefixLength(),
                    ...$attributes,
                ], $ips));
            }

            return $reserved;
        });
    }

    /**
     * The row for one address, free to be given to a server. Nothing is assigned here: the caller
     * assigns it as it would any other free address.
     *
     * @param  string  $ip  As typed, for the errors.
     * @param  string  $field  The request field the errors belong to.
     *
     * @throws ValidationException
     */
    public function takeFree(AddressBlock $block, string $ip, string $field): Address
    {
        $unit = $block->unitContaining($ip);

        if ($unit === null || ! $block->containsAddress($ip)) {
            throw ValidationException::withMessages([$field => __(":ip isn't a valid address.", ['ip' => $ip])]);
        }

        if (in_array($unit, $block->systemReservedAddresses(), true)) {
            throw ValidationException::withMessages([$field => __(":ip is the pool's network, broadcast or gateway address.", ['ip' => $ip])]);
        }

        return $this->connection->transaction(function () use ($block, $ip, $unit, $field): Address {
            $this->lock($block);

            $held = $this->rowsByUnit($block, [$unit])->get($unit);

            if ($held?->contains(fn (Address $address): bool => $address->server_id !== null)) {
                throw ValidationException::withMessages([$field => __(':ip is in use by another server.', ['ip' => $ip])]);
            }

            if ($held?->contains(fn (Address $address): bool => $address->state !== AddressState::Available)) {
                throw ValidationException::withMessages([$field => __(':ip is reserved.', ['ip' => $ip])]);
            }

            $address = $held?->first() ?? Address::query()->create([
                'address_block_id' => $block->id,
                'ip' => $unit,
                'prefix_length' => $block->addressPrefixLength(),
                'state' => AddressState::Available,
            ]);

            return $address->load('addressBlock');
        });
    }

    /** The allocator mints under the same lock, so the two can't both write a unit. */
    private function lock(AddressBlock $block): void
    {
        AddressBlock::query()->whereKey($block->id)->lockForUpdate()->first();

        if ($block->isSparse()) {
            $this->allocation->reserveLowSystemAddresses($block);
        }
    }

    /**
     * The rows inside the given units, locked. A row isn't always at the start of its unit: an
     * imported one holds the guest's own address.
     *
     * @param  list<string>  $units
     * @return Collection<string, \Illuminate\Database\Eloquent\Collection<int, Address>>
     */
    private function rowsByUnit(AddressBlock $block, array $units): Collection
    {
        return $block->addresses()
            ->whereRaw('host(network(set_masklen(ip, ?)))::inet = ANY (?::inet[])', [
                $block->prefix_length_to,
                '{'.implode(',', $units).'}',
            ])
            ->orderBy('ip')
            ->lockForUpdate()
            ->get()
            ->groupBy(fn (Address $address): ?string => $block->unitContaining($address->ip));
    }
}
