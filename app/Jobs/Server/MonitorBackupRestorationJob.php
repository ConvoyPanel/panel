<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Facades\Audit;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\Backup;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\SystemActor;
use App\Services\Backups\RestoredGuestService;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Support\Backups\RestorePlan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Follows a restore's Proxmox task to its end, and reports how it ended: the
 * restore deployment's step completes or fails with the task's reason. After a
 * restore that worked, {@see ApplyRestoredSettingsJob} gives the guest its own
 * settings back. After one that failed the server is ready again, so it can be
 * restored again or rebuilt, and its activity has an entry.
 */
class MonitorBackupRestorationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Long enough to put disks back after a restore that failed. */
    public int $timeout = 120;

    /**
     * The backup being restored, for the activity entry when it fails. Not
     * promoted, so a payload queued before this existed reads null rather than
     * an uninitialized property (see QueuedJobSignatures).
     */
    public ?int $backupId = null;

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function __construct(
        #[WithoutRelations]
        public Server $server,
        public string $upid,
        ?int $backupId = null,
    ) {
        $this->backupId = $backupId;
    }

    public function middleware(): array
    {
        return [new ExpiringWithoutOverlapping((string) $this->server->id, $this->timeout)];
    }

    public function handle(ProxmoxActivityClient $client, ProvisioningService $provisioning, RestoredGuestService $guest): void
    {
        $task = $client->setServer($this->server)->getStatus($this->upid);

        if ($task->status === TaskStatus::RUNNING) {
            $this->release(3);

            return;
        }

        // Reported rather than thrown: a restore that finished is not undone
        // by this, and failing here would leave the server stuck restoring.
        try {
            $provisioning->dropStaleCicustom($this->server);
        } catch (Throwable $e) {
            report($e);
        }

        // OK and WARNINGS are both successful exits; anything else is PVE's
        // reason. A restore can fail after it has replaced the disks, so a
        // failure is never reported as a restore.
        $failure = $task->exitStatus instanceof TaskExitStatus
            ? null
            : new RuntimeException('Proxmox could not restore the backup: '.$this->reason($client, $task->exitStatus));

        $step = DeploymentStep::query()
            ->where('task_upid', $this->upid)
            ->whereHas('deployment', fn ($query) => $query
                ->where('server_id', $this->server->id)
                ->where('type', DeploymentType::RESTORE))
            ->first();

        $context = $step?->deployment->context['restore'] ?? null;
        $plan = is_array($context) ? RestorePlan::fromArray($context) : null;
        $lifecycle = $failure !== null && ($step?->deployment->context['after_failed_install'] ?? false)
            ? ServerLifecycle::INSTALL_FAILED
            : ServerLifecycle::READY;

        // Proxmox is done, and the guest now has the backup's plan and network.
        // The server isn't ready until it has its own again.
        if ($failure === null && $plan !== null) {
            $step->markCompleted();

            ApplyRestoredSettingsJob::dispatch($step->deployment);

            return;
        }

        // The disks added since the backup were taken off for the restore, and
        // go back on whether it worked or not.
        if ($plan !== null) {
            try {
                $guest->revert($this->server, $plan);
                $step->deployment->update(['context' => null]);
            } catch (Throwable $e) {
                // Kept on the deployment, so the next restore can still find
                // the disks and the firewall rules.
                report($e);
            }

            $this->skipSettings($step);
        }

        DB::transaction(function () use ($step, $failure, $lifecycle) {
            if ($step !== null) {
                $failure === null ? $step->markCompleted() : $step->markFailed($failure);

                $step->deployment->update([
                    'status' => $failure === null ? DeploymentStatus::COMPLETED : DeploymentStatus::FAILED,
                    'completed_at' => now(),
                ]);
            }

            $this->server->update(['lifecycle' => $lifecycle]);
        });

        if ($failure !== null) {
            $backup = $this->backupId === null ? null : Backup::query()->find($this->backupId);

            Audit::record(
                AuditEvent::SERVER_BACKUP_RESTORE_FAILED,
                subject: $this->server,
                properties: array_filter([
                    'backup' => $backup?->name,
                    'backup_uuid' => $backup?->uuid,
                    'error_code' => $step?->fresh()?->error_code,
                ]),
                actor: SystemActor::instance(),
            );
        }
    }

    /** The step that never runs because the restore before it failed. */
    private function skipSettings(DeploymentStep $step): void
    {
        $step->deployment->steps()
            ->where('name', 'apply-settings')
            ->where('status', DeploymentStatus::PENDING)
            ->delete();
    }

    /**
     * What went wrong. The exit status of a restore that failed mid-way is
     * only the command that failed, and the log line before it says why.
     */
    private function reason(ProxmoxActivityClient $client, ?string $exitStatus): string
    {
        try {
            foreach ($client->getLogsByTask($this->upid, limitLinesTo: 500) as $line) {
                if (preg_match('/restore failed|no space left/i', $line->text) === 1) {
                    return trim($line->text);
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        return $exitStatus ?? 'the task failed without a reason.';
    }
}
