<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;

/** A disk that a rebuild erases. */
class ErasedDiskData extends Data
{
    public function __construct(
        /** Bytes. */
        public int $size,
        /** Whether it's the system disk, which the new operating system goes on. */
        public bool $isPrimary,
    ) {}
}
