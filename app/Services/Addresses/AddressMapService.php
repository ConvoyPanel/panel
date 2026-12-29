<?php

namespace App\Services\Addresses;

use App\Data\Ipam\AddressMapData;
use App\Data\Ipam\AddressMapUnitData;
use App\Data\Ipam\AddressMapWindowData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Network\AddressVersion;
use App\Models\Address;
use App\Models\AddressBlock;
use App\Support\IpAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A block's address space, drawn as one cell per unit.
 *
 * The list answers "what is this address"; a paginated table cannot answer "where is the next free
 * run", which is the question a /24 is actually opened with. This returns every unit, including
 * the ones with no address row yet, so the UI can draw the space instead of asking the operator to
 * page through it.
 */
class AddressMapService
{
    /** How many parts in use a large block's map offers as shortcuts. */
    private const SHORTCUTS = 6;

    public function __construct(
        private AddressAllocationService $allocation,
        private BlockAddressParser $parser,
    ) {}

    /**
     * @param  ?string  $at  An address in the part of a large block to draw.
     * @param  ?string  $find  An address, a range, a server's name or a note to go to instead.
     *
     * @throws ValidationException
     */
    public function read(AddressBlock $block, ?string $at = null, ?string $find = null): AddressMapData
    {
        $match = filled($find) ? $this->match($block, trim($find)) : null;
        $isWhole = ! $block->isSparse() && $block->totalUnits() <= AddressMapData::MAX_UNITS;
        $first = $isWhole
            ? $block->firstAllocatableAddress()
            : $this->windowStart($block, $match[0] ?? $at ?? $block->firstAllocatableAddress());

        return new AddressMapData(
            window: $isWhole ? null : $this->window($block, $first),
            nextFree: $this->allocation->nextFree($block),
            units: $this->draw($block, $this->run($block, $first, $isWhole ? $block->totalUnits() : AddressMapData::WINDOW_UNITS)),
            match: $match === null ? null : $this->draw($block, $match),
        );
    }

    /**
     * The units text names: an exact server name or note first, so a server called `db1` isn't read
     * as an address, then an address or a range, then part of a name.
     *
     * @return non-empty-list<string>
     *
     * @throws ValidationException
     */
    private function match(AddressBlock $block, string $text): array
    {
        return $this->labeled($block, $text)
            ?: $this->parser->parse($block, $text, 'find', allowShort: true)
            ?: $this->labeled($block, $this->labelLike($block, $text))
            ?: throw ValidationException::withMessages([
                'find' => __('Nothing in this block matches ":text".', ['text' => $text]),
            ]);
    }

    /**
     * Every address with this server or note, however its capitals are typed.
     *
     * @return list<string>
     */
    private function labeled(AddressBlock $block, ?string $label): array
    {
        if ($label === null) {
            return [];
        }

        return $block->addresses()
            ->where(fn (Builder $query) => $query
                ->whereRaw('lower(note) = lower(?)', [$label])
                ->orWhereHas('server', fn (Builder $server) => $server->whereRaw('lower(name) = lower(?)', [$label])))
            ->orderBy('ip')
            ->limit(AddressMapData::MAX_UNITS)
            ->pluck('ip')
            ->map(fn (string $ip): ?string => $block->unitContaining($ip))
            ->unique()
            ->values()
            ->all();
    }

    /** The server or note of the lowest address where one contains this text. */
    private function labelLike(AddressBlock $block, string $text): ?string
    {
        $contains = '%'.addcslashes($text, '\\%_').'%';

        $address = $block->addresses()
            ->with('server:id,name')
            ->where(fn (Builder $query) => $query
                ->where('note', 'ilike', $contains)
                ->orWhereHas('server', fn (Builder $server) => $server->where('name', 'ilike', $contains)))
            ->orderBy('ip')
            ->first();

        return $address?->server->name ?? $address?->note;
    }

    /** The first address of the part $ip is in. */
    private function windowStart(AddressBlock $block, string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || ! $block->containsAddress($ip)) {
            throw ValidationException::withMessages(['at' => __(":ip isn't in this block.", ['ip' => $ip])]);
        }

        $offset = gmp_sub(IpAddress::toNumber($ip), $this->start($block));

        return $this->addressAt($block, gmp_sub($offset, gmp_mod($offset, $this->windowSize($block))));
    }

    private function window(AddressBlock $block, string $first): AddressMapWindowData
    {
        $offset = gmp_sub(IpAddress::toNumber($first), $this->start($block));
        $size = $this->windowSize($block);
        $next = $this->addressAt($block, gmp_add($offset, $size));

        return new AddressMapWindowData(
            previous: gmp_sign($offset) > 0 ? $this->addressAt($block, gmp_sub($offset, $size)) : null,
            next: $next !== null && $block->containsAddress($next) ? $next : null,
            inUse: array_column(DB::select(
                <<<'SQL'
                SELECT host(part) AS ip FROM (
                    SELECT DISTINCT network(set_masklen(ip, ?)) AS part
                    FROM addresses
                    WHERE address_block_id = ? AND state != ? AND state_reason IS DISTINCT FROM ?
                    ORDER BY part
                    LIMIT ?
                ) parts
                SQL,
                [
                    $block->prefix_length_to - AddressMapData::WINDOW_BITS,
                    $block->id,
                    AddressState::Available->value,
                    AddressStateReason::System->value,
                    self::SHORTCUTS,
                ],
            ), 'ip'),
        );
    }

    /** @return list<string> $count units in a row, from $first. */
    private function run(AddressBlock $block, string $first, int $count): array
    {
        $offset = gmp_sub(IpAddress::toNumber($first), $this->start($block));
        $stride = $block->unitStride();

        return array_map(
            fn (int $index): string => (string) $this->addressAt($block, gmp_add($offset, gmp_mul($stride, $index))),
            range(0, $count - 1),
        );
    }

    /**
     * One cell per unit. Rows are placed by the unit they're in, not by their order: generation
     * writes in address order, but one deletion would shift every later cell.
     *
     * @param  non-empty-list<string>  $units  In address order.
     * @return list<AddressMapUnitData>
     */
    private function draw(AddressBlock $block, array $units): array
    {
        $isSparse = $block->isSparse();
        $system = array_flip($block->systemReservedAddresses());
        $rows = [];

        $block->addresses()
            ->with('server:id,name')
            ->whereRaw('host(network(set_masklen(ip, ?)))::inet BETWEEN ?::inet AND ?::inet', [
                $block->prefix_length_to, $units[0], $units[count($units) - 1],
            ])
            ->chunkById(1000, function ($addresses) use (&$rows, $block): void {
                /** @var Address $address */
                foreach ($addresses as $address) {
                    $unit = $block->unitContaining($address->ip);

                    // Imported addresses can share a unit. One that's taken says more than a free one.
                    if (! isset($rows[$unit]) || $rows[$unit]->state === AddressState::Available) {
                        $rows[$unit] = $address;
                    }
                }
            });

        return array_map(function (string $unit) use ($rows, $system, $isSparse): AddressMapUnitData {
            $address = $rows[$unit] ?? null;

            return new AddressMapUnitData(
                state: match (true) {
                    $address === null => match (true) {
                        ! $isSparse => 'ungenerated',
                        isset($system[$unit]) => 'system',
                        default => 'available',
                    },
                    $address->state === AddressState::Assigned => 'assigned',
                    $address->isSystemReserved() => 'system',
                    $address->state_reason === AddressStateReason::Migration => 'migrating',
                    $address->state_reason === AddressStateReason::Conflict => 'conflict',
                    $address->state === AddressState::Reserved => 'reserved',
                    default => 'available',
                },
                ip: $unit,
                addressId: $address?->id,
                serverName: $address?->server?->name,
                note: $address?->note,
            );
        }, $units);
    }

    private function start(AddressBlock $block): \GMP
    {
        return IpAddress::toNumber($block->firstAllocatableAddress());
    }

    /** How many addresses one part spans. */
    private function windowSize(AddressBlock $block): \GMP
    {
        return gmp_mul($block->unitStride(), AddressMapData::WINDOW_UNITS);
    }

    private function addressAt(AddressBlock $block, \GMP $offset): ?string
    {
        return IpAddress::fromNumber(gmp_add($this->start($block), $offset), $block->version === AddressVersion::IPv6);
    }
}
