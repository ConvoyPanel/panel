<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\StopWithMigration;
use App\Models\Deployment;
use App\Services\Servers\LostMigrationService;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Undoes a migration that hasn't had a job run for a while.
 *
 * A job rather than part of the command that notices it: when the workers were
 * only stopped or behind, the migration's own job is ahead of this one in the
 * queue and leaves its mark first ({@see StopWithMigration}). One that waits
 * for its next attempt goes back in the queue when it is due, so this looks
 * twice.
 */
class UndoLostMigrationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Longer than the longest wait between two attempts of a migration's job. */
    private const SECOND_LOOK_SECONDS = 90;

    public int $tries = 2;

    public int $uniqueFor = 600;

    public function __construct(public int $deploymentId) {}

    public function uniqueId(): string
    {
        return (string) $this->deploymentId;
    }

    public function handle(LostMigrationService $migrations): void
    {
        $deployment = Deployment::find($this->deploymentId);

        if ($deployment === null || $deployment->status->isTerminal() || DeploymentPulse::isBeating($deployment->id)) {
            return;
        }

        // Somebody who cancels isn't kept waiting.
        if ($this->attempts() < 2 && ! $deployment->isCancelRequested()) {
            $this->release(self::SECOND_LOOK_SECONDS);

            return;
        }

        try {
            if ($migrations->isStillMoving($deployment)) {
                return;
            }
        } catch (ConnectionException) {
            // Asked again when the migration is found lost the next time.
            return;
        }

        $migrations->undo($deployment->server, $deployment);
    }
}
