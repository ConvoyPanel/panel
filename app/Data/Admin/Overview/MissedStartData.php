<?php

namespace App\Data\Admin\Overview;

use App\Data\Server\ServerImageData;
use App\Enums\Server\MissedStartCause;
use Spatie\LaravelData\Data;

/** A server that ran before its node restarted and is off now. */
class MissedStartData extends Data
{
    public function __construct(
        public int $id,
        public string $uuid,
        public string $name,
        public string $ownerName,
        public ?ServerImageData $image,
        public MissedStartCause $cause,
        /** The storage that was offline. */
        public ?string $storage,
        /** What Proxmox said when it couldn't start it. */
        public ?string $error,
    ) {}
}
