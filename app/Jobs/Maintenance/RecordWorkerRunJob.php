<?php

namespace App\Jobs\Maintenance;

use App\Services\Admin\BackgroundJobs;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Shows that a worker takes jobs from the queue people wait for. */
class RecordWorkerRunJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Without a worker the queue would fill with these. */
    public int $uniqueFor = 600;

    public function handle(BackgroundJobs $jobs): void
    {
        $jobs->workerRan();
    }
}
