<?php

namespace App\Data\Admin\NodeChanges;

use App\Data\Server\GuestLocationData;
use App\Enums\Node\NodeChangeKind;
use Spatie\LaravelData\Data;

class ComparedServerData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $name,
        public string $ownerName,
        public int $nodeId,
        public string $nodeName,
        public int $vmid,
        /** Another VM has the server's VMID now. */
        public bool $isReplaced,
        /** Set for a server that changes when the pause ends. */
        public ?NodeChangeKind $change,
        /**
         * The VMs with its UUID, when its own node doesn't have it.
         *
         * @var list<GuestLocationData>
         */
        public array $guestLocations,
    ) {}
}
