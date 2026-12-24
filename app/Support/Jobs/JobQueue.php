<?php

namespace App\Support\Jobs;

/** The queues config/horizon.php has workers for, next to `default`. */
final class JobQueue
{
    /**
     * What the scheduler repeats every few minutes: usage, speed limits,
     * versions. Its own workers, so a lot of it never holds up a power action
     * or a build.
     */
    public const SYNC = 'sync';
}
