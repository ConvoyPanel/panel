<?php

namespace App\Jobs\Middleware;

use App\Models\DeploymentStep;
use App\Support\Jobs\TransientFailure;
use App\Traits\Jobs\FailsWithStep;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Ends a deployment step that can't succeed, with the reason it had.
 *
 * A job with `retryUntil()` is retried on every exception until that time is
 * up, whatever its `$tries` says. For a job that polls for hours, that turned
 * one final answer from the node ("the export failed") into hours of asking
 * again while the guest stayed stopped and nobody was told.
 *
 * So an exception that isn't a {@see TransientFailure} fails the job at once.
 * One that is may be retried, after the wait in {@see FailsWithStep::backoff()},
 * until every attempt has failed for the given number of minutes. One attempt
 * that works starts that count over.
 */
class GiveUpOnFailure
{
    public function __construct(public int $minutes) {}

    /**
     * @param  object  $job  a job using {@see InteractsWithQueue}, with a `$step`
     */
    public function handle(object $job, Closure $next): void
    {
        /** @var DeploymentStep $step */
        $step = $job->step;
        $key = self::key($step);

        try {
            $next($job);
        } catch (Throwable $exception) {
            $since = Cache::get($key)['since'] ?? now()->getTimestamp();

            // The message outlives the attempt for {@see lastFailure()}.
            Cache::put($key, [
                'since' => $since,
                'message' => $exception->getMessage(),
                'minutes' => $this->minutes,
                'unreachable' => self::isUnanswered($exception),
            ], now()->addDay());

            if (! TransientFailure::is($exception) || now()->getTimestamp() - $since >= $this->minutes * 60) {
                // Failed before it is thrown again: the worker reports it once
                // and leaves a job that has already failed alone.
                $job->fail($exception);
            }

            throw $exception;
        }

        Cache::forget($key);
    }

    /**
     * What the last attempt at a step failed with, for when the queue gives
     * up first and only says that the job was attempted too many times.
     */
    public static function lastFailure(DeploymentStep $step): ?string
    {
        return Cache::get(self::key($step))['message'] ?? null;
    }

    /** For a step that somebody has tried again, which starts its count over. */
    public static function forget(DeploymentStep $step): void
    {
        Cache::forget(self::key($step));
    }

    /**
     * Since when a node the step needs hasn't answered, and after how many
     * minutes the step is given up. Null while the step works or fails for
     * another reason.
     *
     * @return ?array{since: CarbonImmutable, minutes: int}
     */
    public static function waiting(DeploymentStep $step): ?array
    {
        $failure = Cache::get(self::key($step));

        if (! ($failure['unreachable'] ?? false)) {
            return null;
        }

        return [
            'since' => CarbonImmutable::createFromTimestamp($failure['since']),
            'minutes' => $failure['minutes'],
        ];
    }

    private static function isUnanswered(Throwable $exception): bool
    {
        return $exception instanceof ConnectionException || $exception->getPrevious() instanceof ConnectionException;
    }

    private static function key(DeploymentStep $step): string
    {
        return "deployment-step:{$step->id}:failure";
    }
}
