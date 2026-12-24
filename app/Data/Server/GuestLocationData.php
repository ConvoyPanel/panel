<?php

namespace App\Data\Server;

use App\Models\UnmanagedGuest;
use Spatie\LaravelData\Data;

/** Where a server's VM is when it isn't where Convoy has the server. */
class GuestLocationData extends Data
{
    public function __construct(
        public int $nodeId,
        public string $nodeName,
        public int $vmid,
    ) {}

    public static function fromModel(UnmanagedGuest $guest): self
    {
        return new self($guest->node_id, $guest->node->display_name, $guest->vmid);
    }
}
