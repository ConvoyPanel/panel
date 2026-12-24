<?php

namespace App\Data\Admin\Overview;

use Spatie\LaravelData\Data;

class AddressUsageData extends Data
{
    public function __construct(
        public int $pools,
        /** The addresses of all sized blocks that can be given out. */
        public int $total,
        /** Assigned, or reserved by an admin. */
        public int $inUse,
        public int $assigned,
        public int $available,
        public float $percent,
    ) {}
}
