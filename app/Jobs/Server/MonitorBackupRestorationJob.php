<?php

namespace App\Jobs\Server;

use App\Console\Commands\Maintenance\ResumeLostRestoresCommand;
use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerLifecycle;
use App\Facades\Audit;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Backup;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\SystemActor;
use App\Services\Backups\RestoredGuestService;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Servers\SendServerPowerCommand;
use App\Support\Backups\RestorePlan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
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
class MonitorBackupRestorationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** One line per percent of every disk, below what Proxmox says about each. */
    private const LOG_LINES = 2000;

    /** Long enough to put disks back after a restore that failed. */
    public int $timeout = 120;

    /** As long as it may run. {@see ResumeLostRestoresCommand} queues it again once its lock is gone. */
    public int $uniqueFor = 86400;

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

    public function uniqueId(): string
    {
        return "{$this->server->id}:{$this->upid}";
    }

    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused, new ExpiringWithoutOverlapping((string) $this->server->id, $this->timeout)];
    }

    public function handle(
        ProxmoxActivityClient $client,
        ProvisioningService $provisioning,
        RestoredGuestService $guest,
        SendServerPowerCommand $power,
    ): void {
        $step = $this->step();

        // It was seen to its end before, or was given up on.
        if ($step?->status->isTerminal()) {
            return;
        }

        $task = $client->setServer($this->server)->getStatus($this->upid);

        if ($task->status === TaskStatus::RUNNING) {
            // The restore goes on whether its log can be read or not.
            rescue(fn () => $this->recordProgress($client));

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
                $step->deployment->update(['context' => Arr::only($step->deployment->context ?? [], ['backup'])]);
            } catch (Throwable $e) {
                // Kept on the deployment, so the next restore can still find
                // the disks and the firewall rules.
                report($e);
            }

            $this->skipRest($step);
        }

        DB::transaction(function () use ($step, $failure, $lifecycle): void {
            $this->server->update(['lifecycle' => $lifecycle]);

            if ($step !== null) {
                $failure === null ? $step->markCompleted() : $step->markFailed($failure);

                $step->deployment->update([
                    'status' => $failure === null ? DeploymentStatus::COMPLETED : DeploymentStatus::FAILED,
                    'completed_at' => now(),
                ]);
            }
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

            // It was shut down for a restore that Proxmox refused before it changed anything.
            if ($step?->deployment->should_start_on_completion
                && FailureCause::tryFrom((string) $step->fresh()?->error_code)?->stopsRestoreBeforeDisks()) {
                rescue(fn () => $power->handle($this->server, PowerCommand::START));
            }
        }
    }

    private function step(): ?DeploymentStep
    {
        return DeploymentStep::query()
            ->where('task_upid', $this->upid)
            ->whereHas('deployment', fn ($query) => $query
                ->where('server_id', $this->server->id)
                ->where('type', DeploymentType::RESTORE))
            ->first();
    }

    /**
     * How far the copy is, from the task's log. A file is read in one go:
     *
     *     new volume ID is 'local-lvm:vm-100-disk-0'
     *     progress 42% (read 14431092736 bytes, duration 31 sec)
     *
     * From a backup server the disks come one after the other, each counting to 100 again after a
     * line that starts with "restore proxmox backup image", so they share the bar.
     */
    private function recordProgress(ProxmoxActivityClient $client): void
    {
        $disks = 0;
        $started = 0;
        $percent = null;

        foreach ($client->getLogsByTask($this->upid, limitLinesTo: self::LOG_LINES) as $line) {
            if (str_starts_with($line->text, 'new volume ID is ') && ! str_contains($line->text, 'cloudinit')) {
                $disks++;
            } elseif (str_starts_with($line->text, 'restore proxmox backup image')) {
                $started++;
                $percent = 0;
            } elseif (preg_match('/^progress (\d{1,3})% \(read /', $line->text, $matches) === 1) {
                $percent = min((int) $matches[1], 100);
            }
        }

        if ($percent === null) {
            return;
        }

        $this->step()?->update([
            'progress_mode' => ProgressMode::DETERMINATE,
            'progress_current' => max($started - 1, 0) * 100 + $percent,
            'progress_total' => ($started === 0 ? 1 : max($disks, $started)) * 100,
        ]);
    }

    /** The steps that never run because the restore before them failed. */
    private function skipRest(DeploymentStep $step): void
    {
        $step->deployment->steps()
            ->whereIn('name', ['apply-settings', 'start-vm'])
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
