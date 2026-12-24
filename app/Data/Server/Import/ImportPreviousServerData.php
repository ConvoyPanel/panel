<?php

namespace App\Data\Server\Import;

use App\Models\Server;
use Spatie\LaravelData\Data;

/** The server that lost its VM to another place, and where Convoy still has it. */
class ImportPreviousServerData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $nodeName,
        public readonly int $vmid,
    ) {}

    public static function fromModel(Server $server): self
    {
        return new self($server->id, $server->name, $server->node->display_name, $server->vmid);
    }
}
