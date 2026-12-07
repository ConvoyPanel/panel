<?php

namespace App\Data\Server\Import;

use Spatie\LaravelData\Data;

/** A node, or a cluster through one of its nodes, that couldn't be asked for its guests. */
class UnreachableScopeData extends Data
{
    public function __construct(
        public readonly int $nodeId,
        public readonly string $nodeName,
        /** Proxmox's or the transport's own error text. */
        public readonly string $reason,
    ) {}
}
