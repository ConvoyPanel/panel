<?php

namespace App\Traits\Jobs;

use App\Jobs\Middleware\GiveUpOnFailure;
use App\Models\DeploymentStep;
use Illuminate\Queue\MaxAttemptsExceededException;
use RuntimeException;
use Throwable;

/**
 * @property DeploymentStep $step
 */
trait FailsWithStep
{
    /**
     * Seconds before another attempt after one that threw. Laravel's default
     * is none, which asks a node that is down or busy again several times a
     * second. A job that releases itself to poll sets its own delay.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 15, 30];
    }

    /**
     * Laravel calls this once, after a job's retries are exhausted. The step's
     * own guarded transition decides what that means: a step that already
     * completed on a successful attempt stays completed.
     */
    public function failed(?Throwable $exception): void
    {
        if ($exception instanceof MaxAttemptsExceededException) {
            $reason = GiveUpOnFailure::lastFailure($this->step);
            $exception = $reason === null ? $exception : new RuntimeException($reason, previous: $exception);
        }

        $this->step->markFailed($exception);
    }
}
