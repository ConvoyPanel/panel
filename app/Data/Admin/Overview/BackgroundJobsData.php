<?php

namespace App\Data\Admin\Overview;

use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/** The scheduler or the queue worker has stopped. */
class BackgroundJobsData extends Data
{
    public function __construct(
        /** The last time it ran. */
        public CarbonImmutable $since,
        /** False when it's the worker that stopped, or can't keep up. */
        public bool $schedulerStopped,
    ) {}
}
