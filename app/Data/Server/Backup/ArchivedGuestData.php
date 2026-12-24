<?php

namespace App\Data\Server\Backup;

use Spatie\LaravelData\Data;

/** The VM in a backup that Convoy doesn't know as the server's, next to the one the server has. */
class ArchivedGuestData extends Data
{
    public function __construct(
        public ?string $name,
        /** @var string[] The ones Proxmox gave it. */
        public array $addresses,
        public ?string $uuid,
        /** The UUID of the server's VM, once the panel has read it. */
        public ?string $serverUuid,
    ) {}
}
