<?php

namespace App\Data\Admin\NodeChanges;

use Spatie\LaravelData\Data;

/** A node whose VMs haven't been looked at since the backup was restored. */
class UncheckedNodeData extends Data
{
    public function __construct(
        public int $id,
        public string $displayName,
        /** False while the check is only waiting its turn. */
        public bool $isUnreachable,
    ) {}
}
