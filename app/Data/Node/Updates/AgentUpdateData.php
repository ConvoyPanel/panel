<?php

namespace App\Data\Node\Updates;

use Spatie\LaravelData\Data;

/** A newer Anchor release than the one a node runs. */
class AgentUpdateData extends Data
{
    public function __construct(
        public string $version,
        /** Its release notes. Null when the panel hasn't been able to read the releases. */
        public ?string $releaseUrl,
        public ?string $releasedAt,
        /**
         * Whether the node needs it for security: the version it runs doesn't
         * check that a reply came from the panel.
         */
        public bool $isSecurityUpdate,
    ) {}
}
