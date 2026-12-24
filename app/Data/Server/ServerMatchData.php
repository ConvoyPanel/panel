<?php

namespace App\Data\Server;

use App\Enums\Server\ServerSearchField;
use Spatie\LaravelData\Data;

/** What a search found a server by. */
class ServerMatchData extends Data
{
    public function __construct(
        public ServerSearchField $field,
        /** The hostname, the address, the VMID, the UUID, or the owner's name or email. */
        public string $value,
    ) {}
}
