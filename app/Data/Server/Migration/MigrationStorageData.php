<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/** A storage on the destination the server's disks can go to, or why not. */
class MigrationStorageData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        /** What Convoy may still use on it. Null when the node hasn't said. */
        public readonly ?int $freeBytes,
        public readonly ?string $refusal,
    ) {}
}
