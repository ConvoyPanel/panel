<?php

namespace App\Data\Admin\NodeChanges;

use App\Services\Nodes\NodeChangePause;
use Spatie\LaravelData\Data;

/** {@see NodeChangePause} */
class NodeChangePauseData extends Data
{
    public function __construct(
        public bool $isPaused,
        public ?string $pausedAt,
        /** When the backup was made that was restored. */
        public ?string $backupMadeAt,
    ) {}
}
