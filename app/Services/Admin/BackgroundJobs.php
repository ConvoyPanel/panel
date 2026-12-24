<?php

namespace App\Services\Admin;

use App\Data\Admin\Overview\BackgroundJobsData;
use App\Jobs\Maintenance\RecordWorkerRunJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Whether the scheduler and the queue worker still run. When one of them
 * stops, nothing fails: builds wait, and every status stays as it was.
 *
 * The scheduler records the time each minute, and queues a job that does the
 * same for the worker ({@see RecordWorkerRunJob}).
 */
class BackgroundJobs
{
    /** Two runs missed, and time for the third to get through a busy queue. */
    private const LATE_AFTER_MINUTES = 3;

    private const SCHEDULER = 'background-jobs:scheduler-ran-at';

    private const WORKER = 'background-jobs:worker-ran-at';

    public function schedulerRan(): void
    {
        $this->record(self::SCHEDULER);
    }

    public function workerRan(): void
    {
        $this->record(self::WORKER);
    }

    /** What has stopped and since when, or null while both run. */
    public function stopped(): ?BackgroundJobsData
    {
        try {
            $scheduler = $this->lastRun(self::SCHEDULER);
            $worker = $this->lastRun(self::WORKER);
        } catch (Throwable) {
            // Without a cache there's no telling.
            return null;
        }

        $late = now()->subMinutes(self::LATE_AFTER_MINUTES);

        // The worker's time stands still with the scheduler's, so that one is asked first.
        return match (true) {
            $scheduler->lte($late) => new BackgroundJobsData(since: $scheduler, schedulerStopped: true),
            $worker->lte($late) => new BackgroundJobsData(since: $worker, schedulerStopped: false),
            default => null,
        };
    }

    private function record(string $key): void
    {
        Cache::forever($key, now()->getTimestamp());
    }

    /** The last time on record. On a cache that was just emptied, from now on. */
    private function lastRun(string $key): CarbonImmutable
    {
        return CarbonImmutable::createFromTimestamp(
            Cache::rememberForever($key, fn () => now()->getTimestamp()),
        );
    }
}
