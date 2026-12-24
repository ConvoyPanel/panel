<?php

namespace App\Services\Addresses;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Exceptions\Service\Address\InsufficientAddressesException;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Models\NetworkInterface;
use App\Services\Nodes\UnmanagedGuestService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AddressAllocationService
{
    public function __construct(private UnmanagedGuestService $unmanagedGuests) {}

    /**
     * A block's lowest unit with no row, as `cand`. The unit after another starts one past its last
     * address, rather than a stride away: the 2^64 between two /64s is past what Postgres can add. See {@see mintFromSparseBlock()} for how it's
     * found, and {@see freeUnitBindings()} for its placeholders.
     */
    private const FREE_UNIT_CTE = <<<'SQL'
        WITH units AS (
            SELECT ?::inet AS ip
            UNION
            SELECT host(broadcast(set_masklen(r.ip, ?)))::inet + 1 FROM unnest(?::inet[]) AS r(ip) WHERE r.ip < ?::inet
            UNION
            SELECT host(broadcast(set_masklen(ip, ?)))::inet + 1
            FROM addresses
            WHERE address_block_id = ?
              AND host(network(set_masklen(ip, ?)))::inet < ?::inet
        ),
        cand AS (
            SELECT u.ip FROM units u
            WHERE u.ip <= ?::inet
              AND NOT (u.ip = ANY (?::inet[]))
              AND NOT EXISTS (
                  SELECT 1 FROM addresses a
                  WHERE a.address_block_id = ?
                    AND a.ip >= u.ip
                    AND a.ip <= host(broadcast(set_masklen(u.ip, ?)))::inet
              )
            ORDER BY u.ip
            LIMIT 1
        )
        SQL;

    /**
     * Allocate free addresses to satisfy the requested IPv4/IPv6 counts.
     *
     * Two paths, tried in order:
     *  1. **Reclaim** — pull existing free rows (`server_id IS NULL`) with a single indexed query
     *     per version: `... AND server_id IS NULL ORDER BY ip LIMIT n FOR UPDATE SKIP LOCKED`,
     *     backed by the partial inet index. This is the O(log N + n) hot path and covers both
     *     dense (pre-materialized) blocks and freed rows from sparse blocks. `SKIP LOCKED` makes
     *     concurrent allocations grab *different* rows (no double-assign).
     *  2. **Mint** — if a version is still short, mint fresh rows from its *sparse* blocks (large
     *     v4 / any v6, which are never pre-materialized because that would be billions of rows),
     *     lowest free unit first.
     *     See {@see mintFromSparseBlock()}.
     *
     * This replaced an O(address-space) offset walk — `for ($i = 0; $i < $range->getSize(); ...)`
     * keyed off `prefix_length_from`, effectively unbounded for IPv6 — that also raced.
     *
     * MUST run inside a database transaction: the reclaim row locks and the sparse per-block lock
     * hold the reservation only until the surrounding transaction commits, which is where the
     * caller stamps `server_id` via ServerNetworkService::syncAddresses(). ServerCreationService,
     * the sole caller, wraps the whole create in `DB::transaction()`.
     *
     * @return Collection<int, Address>
     *
     * @throws InsufficientAddressesException
     */
    public function handle(int $networkInterfaceId, int $requestedIpv4, int $requestedIpv6, ?int $vlanTag = null): Collection
    {
        $networkInterface = NetworkInterface::findOrFail($networkInterfaceId);

        // Only the pools serving the server's VLAN on this bridge, given its own tag.
        /** @var Collection<string, Collection<int, AddressBlock>> $blocksByVersion */
        $blocksByVersion = $networkInterface->poolsServing($vlanTag)->with('addressBlocks.addressBlockGroup')->get()
            ->flatMap(fn ($group) => $group->addressBlocks)
            ->groupBy(fn (AddressBlock $block) => $block->version->value);

        return $this->allocateForVersion($networkInterface, $blocksByVersion, AddressVersion::IPv4, $requestedIpv4)
            ->merge($this->allocateForVersion($networkInterface, $blocksByVersion, AddressVersion::IPv6, $requestedIpv6))
            ->values();
    }

    /**
     * @param  Collection<string, Collection<int, AddressBlock>>  $blocksByVersion
     * @return Collection<int, Address>
     *
     * @throws InsufficientAddressesException
     */
    private function allocateForVersion(NetworkInterface $interface, Collection $blocksByVersion, AddressVersion $version, int $count): Collection
    {
        if ($count <= 0) {
            return new Collection;
        }

        /** @var Collection<int, AddressBlock> $blocks */
        $blocks = $blocksByVersion->get($version->value) ?? new Collection;

        if ($blocks->isEmpty()) {
            throw InsufficientAddressesException::noPool($interface, $version);
        }

        // 1. Reclaim existing available rows across every block of this version. Reserved rows
        //    (network/broadcast/gateway or held-out IPs) are excluded — that's the auto-exclusion.
        //    So is an address a VM outside the panel uses, which looks free in the table.
        $result = Address::query()
            ->with('addressBlock')
            ->whereIn('address_block_id', $blocks->pluck('id')->all())
            ->where('state', AddressState::Available)
            ->where(fn (Builder $query) => $blocks->each(fn (AddressBlock $block) => $this->withoutUnmanagedUnits($query, $block)))
            // ip is an inet column, so this orders numerically and is served without a sort by the
            // partial index addresses_available_by_block_ip_idx.
            ->orderBy('ip')
            ->limit($count)
            // FOR UPDATE SKIP LOCKED (Postgres + MySQL 8.0). Laravel has no skip-locked helper.
            ->lock('FOR UPDATE SKIP LOCKED')
            ->get();

        $needed = $count - $result->count();

        // 2. Mint the shortfall from sparse blocks (nothing to mint for dense blocks — their free
        //    rows were already all materialized and thus covered by the reclaim query above).
        foreach ($blocks->filter->isSparse() as $block) {
            if ($needed <= 0) {
                break;
            }

            $minted = $this->mintFromSparseBlock($block, $needed);
            $result = $result->merge($minted);
            $needed -= $minted->count();
        }

        if ($needed > 0) {
            throw InsufficientAddressesException::poolsFull(
                $blocks->pluck('addressBlockGroup')->unique('id')->values(),
                $blocks,
                $version,
                asked: $count,
                free: $result->count(),
            );
        }

        return $result;
    }

    /**
     * Mint up to $count fresh addresses from a sparse block, each the lowest unit with no row.
     *
     * A free unit is either the block's first or the one right after a unit that has a row, so the
     * candidates are those and nothing walks the address space: a v6 /64 hands out its first N
     * addresses without 2^64 of anything. Rows are not only written here, in order: an operator
     * can type any address in the block and an import claims whatever the guest used. Taking the
     * unit after the highest row instead would skip everything under such a row, and call the
     * block full once one sat in its last unit.
     *
     * The block row is locked `FOR UPDATE` first so concurrent allocations against the *same*
     * sparse block serialize (BlockAddressService takes the same lock). Freed rows are not minted
     * again; they re-enter through the reclaim query above.
     *
     * @return Collection<int, Address>
     */
    private function mintFromSparseBlock(AddressBlock $block, int $count): Collection
    {
        // Serialize minting for this block (held until the outer transaction commits).
        DB::table('address_blocks')->where('id', $block->id)->lockForUpdate()->first();

        // The network and the gateway's unit as reserved rows, which the capacity and the map
        // read. The broadcast is left out of the table and out of the candidates below instead.
        $this->reserveLowSystemAddresses($block);

        $mintedIds = [];

        for ($i = 0; $i < $count; $i++) {
            // One statement, so finding the gap and filling it can't interleave. A row's unit is
            // its address masked to the block's output prefix: an imported row holds the guest's
            // own address, which need not be where its unit starts.
            $row = DB::selectOne(
                self::FREE_UNIT_CTE.<<<'SQL'
                , ins AS (
                    INSERT INTO addresses (address_block_id, ip, prefix_length, server_id, state)
                    SELECT ?, ip, ?, NULL, ? FROM cand
                    ON CONFLICT (address_block_id, ip) DO NOTHING
                    RETURNING id
                )
                SELECT EXISTS (SELECT 1 FROM cand) AS ok, (SELECT id FROM ins) AS inserted_id
                SQL,
                [
                    ...$this->freeUnitBindings($block),
                    $block->id, $block->addressPrefixLength(), AddressState::Available->value,
                ],
            );

            // !ok = block exhausted; inserted_id null with ok = a conflict the lock should have
            // prevented. Stop either way rather than loop.
            if (! $row->ok || $row->inserted_id === null) {
                break;
            }

            $mintedIds[] = $row->inserted_id;
        }

        return Address::with('addressBlock')->orderBy('ip')->findMany($mintedIds);
    }

    /** @param  Builder<Address>  $query */
    private function withoutUnmanagedUnits(Builder $query, AddressBlock $block): void
    {
        $units = $this->unmanagedGuests->unitsUsedIn($block);

        if ($units !== []) {
            $query->whereNot(fn (Builder $taken) => $taken
                ->where('address_block_id', $block->id)
                ->whereRaw('host(network(set_masklen(ip, ?)))::inet = ANY (?::inet[])', [
                    $block->prefix_length_to,
                    '{'.implode(',', $units).'}',
                ]));
        }
    }

    /** @return list<int|string|null> */
    private function freeUnitBindings(AddressBlock $block): array
    {
        $prefix = $block->prefix_length_to;
        $lastUnit = $block->unitContaining($block->lastAllocatableAddress());
        // Both kinds are skipped, and so is the row an address in use outside the panel would get.
        $reserved = '{'.implode(',', [...$block->systemReservedAddresses(), ...$this->unmanagedGuests->unitsUsedIn($block)]).'}';

        return [
            $block->firstAllocatableAddress(),
            $prefix, $reserved, $lastUnit,
            $prefix, $block->id, $prefix, $lastUnit,
            $lastUnit, $reserved, $block->id, $prefix,
        ];
    }

    /**
     * The block's lowest free address, whether or not it has a row yet. Null when the block is full.
     *
     * Only a suggestion for a form to start on: nothing is written or held.
     */
    public function nextFree(AddressBlock $block): ?string
    {
        return DB::scalar(
            self::FREE_UNIT_CTE.<<<'SQL'

                SELECT host(ip) FROM (
                    SELECT ip FROM cand
                    UNION ALL
                    (
                        SELECT ip FROM addresses
                        WHERE address_block_id = ? AND state = ?
                          AND NOT (host(network(set_masklen(ip, ?)))::inet = ANY (?::inet[]))
                        ORDER BY ip LIMIT 1
                    )
                ) free
                ORDER BY ip
                LIMIT 1
                SQL,
            [
                ...$this->freeUnitBindings($block),
                $block->id, AddressState::Available->value, $block->prefix_length_to,
                '{'.implode(',', $this->unmanagedGuests->unitsUsedIn($block)).'}',
            ],
        );
    }

    /**
     * Holds back the block's gateway after it moved, and frees the address it had. Without it the
     * new gateway stays free, and goes to the next server.
     */
    public function moveSystemReservations(AddressBlock $block): void
    {
        $system = $block->systemReservedAddresses();

        $block->addresses()
            ->where('state', AddressState::Reserved)
            ->where('state_reason', AddressStateReason::System)
            ->whereNotIn('ip', $system)
            ->update(['state' => AddressState::Available, 'state_reason' => null]);

        $block->addresses()
            ->where('state', AddressState::Available)
            ->whereIn('ip', $system)
            ->update(['state' => AddressState::Reserved, 'state_reason' => AddressStateReason::System]);
    }

    /**
     * Ensure the block's network and gateway addresses exist as reserved rows (idempotent). These
     * are the "low" system-reserved addresses; the broadcast is deliberately excluded (see caller).
     */
    public function reserveLowSystemAddresses(AddressBlock $block): void
    {
        $broadcast = $block->version === AddressVersion::IPv4 && $block->prefix_length_from <= 30
            ? $block->lastAllocatableAddress()
            : null;

        foreach ($block->systemReservedAddresses() as $ip) {
            if ($ip === $broadcast) {
                continue;
            }

            DB::insert(
                'INSERT INTO addresses (address_block_id, ip, prefix_length, server_id, state, state_reason)
                 VALUES (?, ?::inet, ?, NULL, ?, ?) ON CONFLICT (address_block_id, ip) DO NOTHING',
                [$block->id, $ip, $block->addressPrefixLength(), AddressState::Reserved->value, AddressStateReason::System->value],
            );
        }
    }
}
