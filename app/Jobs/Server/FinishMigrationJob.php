<?php

namespace App\Jobs\Server;

use App\Actions\Server\MigrateServerAction;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\ServerMigrationTransfer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Throwable;

/**
 * Finishes a migration on its destination after its chain failed or was lost
 * past the point of no return, when the copy there may be the only one.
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

    public int $tries = 3;

    public int $backoff = 30;

    public int $uniqueFor = 600;

    public function __construct(public int $transferId) {}

    public function uniqueId(): string
    {
        return (string) $this->transferId;
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused];
    }

    public function handle(MigrateServerAction $migrations): void
    {
        $transfer = ServerMigrationTransfer::find($this->transferId);

        if ($transfer !== null) {
            $migrations->finish($transfer);
        }
    }

    public function failed(?Throwable $exception): void
    {
        ServerMigrationTransfer::find($this->transferId)?->deployment->fail();
    }
}
