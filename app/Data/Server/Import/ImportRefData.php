<?php

namespace App\Data\Server\Import;

use Spatie\LaravelData\Data;

/** A block, a pool or a server named in a preview, with the id a fix needs. */
class ImportRefData extends Data
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
    ) {}
}
