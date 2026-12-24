<?php

namespace App\Jobs\Server;

use App\Actions\Server\MigrateServerAction;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Deployment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Finishes a migration on its destination after its chain failed or was lost
 * past the point of no return, when the copy there may be the only one, and
 * when an admin has its remaining steps tried again.
 *
 * A job of its own because a chain's catch runs before the job that failed
 * records how its step ended. Started from there directly, what is left of the
 * chain would be marked as failed while it runs.
 */
class FinishMigrationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    /** Long enough for the failed job to be done. */
    public const DELAY_SECONDS = 5;

    /**
     * How long the steps after that point go on trying while a node doesn't
     * answer. The server is off meanwhile, and can't go anywhere else.
     */
    public const PATIENCE_MINUTES = 60;

    public int $tries = 3;

    public int $backoff = 30;

    public int $uniqueFor = 600;

    public function __construct(public int $deploymentId) {}

    /** Unless the migration is over: a chain can run its catch more than once. */
    public static function dispatchFor(Deployment $deployment): void
    {
        if (! $deployment->refresh()->status->isTerminal()) {
            self::dispatch($deployment->id)->delay(now()->addSeconds(self::DELAY_SECONDS));
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->deploymentId;
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused];
    }

    public function handle(MigrateServerAction $migrations): void
    {
        $deployment = Deployment::find($this->deploymentId);

        if ($deployment !== null) {
            $migrations->finish($deployment);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Deployment::find($this->deploymentId)?->fail();
    }
}
