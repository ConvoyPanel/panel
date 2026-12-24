<?php

namespace App\Models\Sorts;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\AddressBlock;
use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Sorts\Sort;

/**
 * The share of a group's usable addresses in use, as its meter draws it: over the blocks small
 * enough to measure. A group with none, or with nothing generated in them, has no share and goes last
 * either way.
 */
class SortsAddressBlockGroupsByUse implements Sort
{
    public function __invoke(Builder $query, bool $descending, string $property): void
    {
        $share = <<<'SQL'
            (select case when sum(counts.generated) > 0 then sum(counts.in_use)::float
                / nullif(sum(power(2, blocks.prefix_length_to - blocks.prefix_length_from)) - sum(counts.system), 0) end
            from address_blocks as blocks
            cross join lateral (
                select
                    count(*) as generated,
                    count(*) filter (where state = ? or (state = ? and state_reason is distinct from ?)) as in_use,
                    count(*) filter (where state = ? and state_reason = ?) as system
                from addresses
                where addresses.address_block_id = blocks.id
            ) as counts
            where blocks.address_block_group_id = address_block_groups.id
                and blocks.prefix_length_to - blocks.prefix_length_from <= ?)
            SQL;

        (new SortsByExpression($share, [
            AddressState::Assigned->value,
            AddressState::Reserved->value,
            AddressStateReason::System->value,
            AddressState::Reserved->value,
            AddressStateReason::System->value,
            AddressBlock::DENSE_MAX_HOST_BITS,
        ]))($query, $descending, $property);
    }
}
