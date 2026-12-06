<?php

namespace App\Data\Server;

use Spatie\LaravelData\Data;

/**
 * The outcome of changing a server's password.
 */
class ServerPasswordChangeData extends Data
{
    public function __construct(
        /** Whether the running guest already has the password. When false, it applies at the next boot. */
        public bool $isApplied,
    ) {}
}
