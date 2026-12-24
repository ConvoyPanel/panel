<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;

class ServerBackupLimitsData extends Data
{
    public function __construct(
        /** -1 for unlimited, 0 for none. */
        public int $count,
        /** Bytes, all of them together; -1 for unlimited. */
        public int $size,
    ) {}
}
