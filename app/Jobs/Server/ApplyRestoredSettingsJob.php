<?php

namespace App\Jobs\Server;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Services\Backups\RestoredGuestService;
use App\Support\Backups\RestorePlan;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The second half of a restore: gives the guest the panel's plan, network and firewall back,
 * and the disks added since the backup.
 *
 * Retried for about a quarter of an hour, which covers a node that restarts. After that the
 * restore has failed, though the backup's data is on the server. It is flagged and can't be
 * started, because the guest still has the backup's network settings.
 */
class ApplyRestoredSettingsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 150;

    public int $maxExceptions = 7;

    /** As long as it may run. */
    public int $uniqueFor = 3600;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120, 240, 300];

    public function __construct(
        #[WithoutRelations]
        public Deployment $deployment,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->deployment->id;
    }

    public function retryUntil(): CarbonImmutable
    {
        return CarbonImmutable::now()->addHour();
    }

    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused, new ExpiringWithoutOverlapping((string) $this->deployment->server_id, $this->timeout)];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(RestoredGuestService $guest): void
    {
        $server = $this->deployment->server;

        // The server has been rebuilt, deleted or given up on since.
        if ($this->deployment->status->isTerminal() || $server->lifecycle !== ServerLifecycle::RESTORING_BACKUP) {
            return;
        }

        // Without the plan this ran before, and was lost before it got to the start.
        if (isset($this->deployment->context['restore'])) {
            $this->step()->run(
                fn () => $guest->finish($server, RestorePlan::fromArray($this->deployment->context['restore'])),
            );

            DB::transaction(function () use ($server): void {
                // The firewall rules in it are on the guest again.
                $this->deployment->update(['context' => Arr::only($this->deployment->context, ['backup'])]);

                if ($server->flag_reason === ServerFlagReason::RESTORE_INCOMPLETE) {
                    $server->clearFlag();
                }
            });
        }

        $start = $this->deployment->steps()->where('name', 'start-vm')->first();

        if ($start === null) {
            $this->deployment->complete();

            return;
        }

        // It was running before the restore. One that doesn't start is restored all the same.
        $deployment = $this->deployment;

        Bus::chain([
            new SendPowerCommandJob($start, PowerCommand::START),
            new CompleteDeploymentJob($deployment),
        ])->catch(fn () => $deployment->complete())->dispatch();
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function () use ($exception): void {
            $server = $this->deployment->server;
            $server->raiseFlag(ServerFlagReason::RESTORE_INCOMPLETE, []);
            $server->update(['lifecycle' => ServerLifecycle::READY]);

            $this->step()->markFailed($exception);
            $this->deployment->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
        });
    }

    private function step(): DeploymentStep
    {
        /** @var DeploymentStep */
        return $this->deployment->steps()->where('name', 'apply-settings')->firstOrFail();
    }
}
