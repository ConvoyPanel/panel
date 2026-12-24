<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/** Disks that go from one storage to one of another name. */
class StorageChangeData extends Data
{
    public function __construct(
        public readonly string $from,
        public readonly string $to,
    ) {}
}
