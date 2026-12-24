<?php

namespace App\Models\Filters;

use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Models\Address;
use Illuminate\Database\Eloquent\Builder;

/**
 * The four states an operator sees, not the three the column stores: a system reservation is a
 * reserved row the panel made and no one can release, so it filters as its own thing. Split exactly
 * the way CountsAddressStates counts them, so a facet's count and the rows it returns can never
 * disagree.
 *
 * @extends FiltersOneOf<Address>
 */
class FiltersAddressState extends FiltersOneOf
{
    public function __construct()
    {
        parent::__construct(
            ['available', 'assigned', 'reserved', 'system'],
            fn (Builder $query, string $state) => match ($state) {
                'assigned' => $query->where('state', AddressState::Assigned),
                'available' => $query->where('state', AddressState::Available),
                'system' => $query
                    ->where('state', AddressState::Reserved)
                    ->where('state_reason', AddressStateReason::System),
                'reserved' => $query
                    ->where('state', AddressState::Reserved)
                    ->where(fn (Builder $reason) => $reason
                        ->whereNull('state_reason')
                        ->orWhere('state_reason', '!=', AddressStateReason::System)),
            },
        );
    }
}
