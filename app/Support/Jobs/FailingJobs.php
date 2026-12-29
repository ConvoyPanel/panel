<?php

namespace App\Support\Jobs;

use App\Traits\Jobs\FailsWithStep;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;

/**
 * For what has to know why a job failed, while it is failing.
 *
 * Laravel calls the catch() of a chain, which ends the deployment, before failed() of the job
 * itself, which writes the reason on the step ({@see FailsWithStep}). JobFailed comes after both.
 */
class FailingJobs
{
    /** @var array<int, Job> the ones this process is working on: a sync job can start another */
    private array $running = [];

    /** @var array<int, list<Closure(): mixed>> by the job they wait for */
    private array $waiting = [];

    public function listen(): void
    {
        Event::listen(function (JobProcessing $event): void {
            $this->running[spl_object_id($event->job)] = $event->job;
        });

        Event::listen([JobFailed::class, JobAttempted::class], function (JobFailed|JobAttempted $event): void {
            $id = spl_object_id($event->job);
            $waiting = $this->waiting[$id] ?? [];

            unset($this->running[$id], $this->waiting[$id]);

            foreach ($waiting as $callback) {
                rescue($callback);
            }
        });
    }

    /** Once the job that is failing has written why. Without one, right away. */
    public function whenExplained(Closure $callback): void
    {
        foreach ($this->running as $id => $job) {
            if ($job->hasFailed()) {
                $this->waiting[$id][] = $callback;

                return;
            }
        }

        $callback();
    }
}
