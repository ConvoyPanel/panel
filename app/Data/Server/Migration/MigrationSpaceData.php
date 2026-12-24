<?php

namespace App\Data\Server\Migration;

use Spatie\LaravelData\Data;

/** Whether the nodes have room for the copy. Both are null when they do. */
class MigrationSpaceData extends Data
{
    public function __construct(
        public readonly ?string $refusal,
        public readonly ?string $warning,
    ) {}
}
