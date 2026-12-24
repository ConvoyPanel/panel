<?php

namespace App\Data\Admin\NodeChanges;

use App\Enums\Server\PowerState;
use Spatie\LaravelData\Data;

/** A VM on a node that has no server in Convoy. */
class ComparedGuestData extends Data
{
    public function __construct(
        public int $nodeId,
        public string $nodeName,
        public int $vmid,
        public ?string $name,
        public ?PowerState $state,
    ) {}
}
