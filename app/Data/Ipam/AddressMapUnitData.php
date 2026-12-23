<?php

namespace App\Data\Ipam;

use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Mappers\SnakeCaseMapper;

/** One cell of the address map. */
#[MapInputName(SnakeCaseMapper::class)]
class AddressMapUnitData extends Data
{
    public function __construct(
        /**
         * 'available' | 'assigned' | 'reserved' | 'system' | 'migrating' | 'conflict' | 'ungenerated'.
         *
         * 'ungenerated' is only for a block whose addresses are generated ahead of time. One that
         * creates them on demand has nothing to generate, so an address with no row is available.
         */
        public string $state,
        public string $ip,
        /** Null where no address row exists yet: the unit is real, the record is not. */
        public ?int $addressId,
        public ?string $serverName,
        /** Why an operator reserved it. */
        public ?string $note,
    ) {}
}
