<?php

namespace App\Data\Admin;

use Spatie\LaravelData\Data;

/** A node named by an update notice. */
class OutdatedNodeData extends Data
{
    public function __construct(
        public int $id,
        public string $displayName,
        /** The version it runs. */
        public ?string $version,
    ) {}
}
