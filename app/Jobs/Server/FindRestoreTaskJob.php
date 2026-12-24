<?php

namespace App\Jobs\Server;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\DeploymentStep;
use App\Services\Backups\RestoreFromBackupService;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Finds out whether Proxmox started a restore whose request wasn't answered. The server stays
 * closed until the node says so, because it may have the backup's network by then.
 */
class FindRestoreTaskJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const POLL_SECONDS = 10;

    /** How long a node that doesn't answer is left alone. */
    private const WAIT_SECONDS = 30;

    public int $timeout = 120;

    public int $uniqueFor = 86400;

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->step->id;
    }

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addDay();
    }

    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused, new ExpiringWithoutOverlapping((string) $this->step->deployment->server_id, $this->timeout)];
    }

    public function handle(RestoreFromBackupService $restore): void
    {
        $deployment = $this->step->deployment;

        if ($deployment->status->isTerminal() || $deployment->server->lifecycle !== ServerLifecycle::RESTORING_BACKUP) {
            return;
        }

        // Found, and only this job's end was lost.
        if ($this->step->task_upid !== null) {
            $restore->follow($deployment);

            return;
        }

        try {
            if (! $restore->findTask($deployment)) {
                $this->release(self::POLL_SECONDS);
            }
        } catch (RequestException|ConnectionException) {
            $this->release(self::WAIT_SECONDS);
        }
    }
}
