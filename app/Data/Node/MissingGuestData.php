<?php

namespace App\Data\Node;

use Spatie\LaravelData\Data;

class MissingGuestData extends Data
{
    public function __construct(
        public int $serverId,
        public string $serverName,
        public int $vmid,
    ) {}
}
