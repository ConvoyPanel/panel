<?php

namespace App\Models\Sorts;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\AddressBlock;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Spatie\QueryBuilder\Sorts\Sort;

/**
 * The block list's columns that are not a plain database column. Each sort ends on the id so a
 * page boundary falls in the same place on every request.
 */
class SortsAddressBlocks implements Sort
{
    public function __invoke(Builder $query, bool $descending, string $property): void
    {
        $direction = $descending ? 'desc' : 'asc';

        match ($property) {
            // What the Name column shows: the name, or the description when there is none.
            'name' => $query->orderByRaw(
                SortsByExpression::alphabetical("coalesce(nullif(address_blocks.name, ''), address_blocks.description)")." {$direction} nulls last",
            ),
            // inet orders v4 before v6, then by address. Same base, smaller prefix first.
            'base_ip' => $query
                ->orderBy('address_blocks.base_ip', $direction)
                ->orderBy('address_blocks.prefix_length_from', $direction),
            // 2^(to - from) units, so the exponent orders them. On-demand blocks are the largest.
            'units' => $query->orderByRaw(
                "address_blocks.prefix_length_to - address_blocks.prefix_length_from {$direction}",
            ),
            // The share of usable addresses in use, as the meter draws it. An on-demand block and
            // one with nothing generated have no share and go last either way; ties fall back to the
            // count in use.
            'in_use' => $query
                ->orderByRaw(
                    'case when address_blocks.prefix_length_to - address_blocks.prefix_length_from <= ? '
                    .'and exists (select 1 from addresses where addresses.address_block_id = address_blocks.id) '
                    ."then {$this->inUse()}::float / nullif(power(2, address_blocks.prefix_length_to - address_blocks.prefix_length_from) - {$this->system()}, 0) "
                    ."end {$direction} nulls last",
                    [
                        AddressBlock::DENSE_MAX_HOST_BITS,
                        ...$this->inUseBindings(),
                        ...$this->systemBindings(),
                    ],
                )
                ->orderByRaw("{$this->inUse()} {$direction}", $this->inUseBindings()),
            default => throw new InvalidArgumentException("No address block sort for [{$property}]."),
        };

        $query->orderBy('address_blocks.id', $direction);
    }

    /** Assigned plus operator-held, the figure the meter calls in use. */
    private function inUse(): string
    {
        return '(select count(*) from addresses where addresses.address_block_id = address_blocks.id '
            .'and (addresses.state = ? or (addresses.state = ? and addresses.state_reason is distinct from ?)))';
    }

    private function inUseBindings(): array
    {
        return [AddressState::Assigned->value, AddressState::Reserved->value, AddressStateReason::System->value];
    }

    /** Network, broadcast and gateway: never usable, so not part of the denominator. */
    private function system(): string
    {
        return '(select count(*) from addresses where addresses.address_block_id = address_blocks.id '
            .'and addresses.state = ? and addresses.state_reason = ?)';
    }

    private function systemBindings(): array
    {
        return [AddressState::Reserved->value, AddressStateReason::System->value];
    }
}
