<?php

namespace App\Data\Admin\Overview;

use Spatie\LaravelData\Data;

/** An address pool that has almost nothing left to give out. */
class LowAddressPoolData extends Data
{
    public function __construct(
        public int $id,
        public string $name,
        public int $left,
        /** Every address it can give out, so without the network, broadcast and gateway ones. */
        public int $total,
    ) {}
}
