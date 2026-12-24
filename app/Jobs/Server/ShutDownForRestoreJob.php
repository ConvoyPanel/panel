<?php

namespace App\Jobs\Server;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\ServerStillRunningException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\DeploymentStep;
use App\Services\Backups\RestoreFromBackupService;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Servers\Power\ServerShutdown;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Waits for a server that shuts down for a restore, and then starts the restore. Nothing is
 * restored if the server is still running after the five minutes a shutdown gets.
 */
class ShutDownForRestoreJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Far longer than a shutdown can take, and a job that was lost to be queued again. */
    private const STALE_HOURS = 1;

    private const POLL_SECONDS = 3;

    /** A node that doesn't answer for a moment is asked again. */
    public int $backoff = 10;

    public int $maxExceptions = 3;

    public int $timeout = 120;

    /** As long as it may run. */
    public int $uniqueFor = ProxmoxPowerClient::SHUTDOWN_TIMEOUT + 600;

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
        return CarbonImmutable::now()->addSeconds(ProxmoxPowerClient::SHUTDOWN_TIMEOUT + 600);
    }

    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused, new ExpiringWithoutOverlapping((string) $this->step->deployment->server_id, $this->timeout)];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(ServerShutdown $shutdown, RestoreFromBackupService $restore): void
    {
        $deployment = $this->step->deployment;

        // Given up on since.
        if ($deployment->status->isTerminal() || $deployment->server->lifecycle !== ServerLifecycle::RESTORING_BACKUP) {
            return;
        }

        // Proxmox has been asked for the restore, and only this job's end was lost.
        if ($restore->isRequested($deployment)) {
            $restore->follow($deployment);

            return;
        }

        // Such as when a backup of the panel was restored. The server has been used since, and
        // going on would overwrite that.
        if (now()->subHours(self::STALE_HOURS)->isAfter($deployment->requested_at)) {
            $restore->abandon($deployment, new RuntimeException('The restore timed out before it began.'));

            return;
        }

        try {
            if (! $this->step->status->isTerminal()) {
                if (! $this->isOff($shutdown)) {
                    $this->release(self::POLL_SECONDS);

                    return;
                }

                $this->step->markCompleted();
            }

            $restore->continue($deployment);
        } catch (ServerStillRunningException|HttpException $e) {
            // The same the next time.
            $this->fail($e);
        }
    }

    /**
     * @throws RequestException
     * @throws ServerStillRunningException
     */
    private function isOff(ServerShutdown $shutdown): bool
    {
        try {
            return $shutdown->isOff($this->step->deployment->server);
        } catch (ConnectionException) {
            // The node can take a moment to answer again, and the shutdown goes on without it.
            return false;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $deployment = $this->step->deployment;
        $restore = app(RestoreFromBackupService::class);

        if ($deployment->status->isTerminal()) {
            return;
        }

        if ($restore->isRequested($deployment)) {
            $restore->follow($deployment);

            return;
        }

        $restore->abandon($deployment, $exception);
    }
}
