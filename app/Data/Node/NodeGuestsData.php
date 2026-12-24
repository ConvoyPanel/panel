<?php

namespace App\Data\Node;

use Spatie\LaravelData\Data;

/** Where a node's VMs and the servers the panel has for it don't match. */
class NodeGuestsData extends Data
{
    /**
     * @param  list<MissingGuestData>  $missing  servers whose VM isn't on the node anymore
     */
    public function __construct(
        public array $missing,
        /** VMs on the node that no server is for. */
        public int $unmanagedCount,
    ) {}
}
