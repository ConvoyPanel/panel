<?php

namespace App\Data\Server;

use App\Enums\Server\PowerState;
use Spatie\LaravelData\Data;

/** A VM with the UUID of a server whose own node doesn't have it. */
class GuestLocationData extends Data
{
    public function __construct(
        public int $nodeId,
        public string $nodeName,
        public int $vmid,
        /** Null when it isn't known. */
        public ?PowerState $state,
    ) {}
}
