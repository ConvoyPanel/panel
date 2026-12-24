<?php

namespace App\Jobs\Backup;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\BackupSchedule;
use App\Models\Server;
use App\Services\Backups\ScheduledBackupService;
use App\Support\Backups\ScheduledBackupSource;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Ramsey\Uuid\Uuid;

/**
 * One server's share of a schedule or policy run.
 *
 * Re-reads the schedule or policy when it runs rather than trusting what was
 * true when it was queued: a client may have turned it off, or an admin taken
 * the permission to do so back, in between.
 *
 * Waits while another backup of the server is still going. Proxmox locks the
 * guest for the length of a backup, so a second one started now would fail,
 * and two schedules sharing a minute is ordinary (a panel-wide policy and a
 * node policy at 03:00, say). It waits the same way for an older backup that
 * has to go first and takes a while to delete.
 */
class RunScheduledBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** How long a run waits on another backup before it is written off. */
    public const MAX_WAIT_MINUTES = 180;

    /** Seconds between looks at whether the other backup has finished. */
    public const WAIT_SECONDS = 60;

    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        #[WithoutRelations]
        public Server $server,
        public BackupTrigger $trigger,
        public int $sourceId,
        public CarbonImmutable $scheduledFor,
    ) {}

    public function retryUntil(): CarbonImmutable
    {
        return $this->scheduledFor->addMinutes(self::MAX_WAIT_MINUTES + 30);
    }

    public function middleware(): array
    {
        return [new ExpiringWithoutOverlapping("scheduled-backup:{$this->server->id}", $this->timeout)];
    }

    public function handle(ScheduledBackupService $service): void
    {
        $server = $this->server;

        // A server mid-install, mid-migration or suspended is not one to back up;
        // the next run picks it up once it is usable again.
        if (! $server->isReady() || $server->isSuspended()) {
            return;
        }

        // Backups are switched off for this server: nothing to take and,
        // since that is the admin's choice, nothing to report as failed.
        if ((int) $server->backup_count_limit === 0) {
            return;
        }

        $source = $this->source();
        if ($source === null) {
            return;
        }

        if ($server->backups()->running()->exists()) {
            if ($this->scheduledFor->diffInMinutes(CarbonImmutable::now()) >= self::MAX_WAIT_MINUTES) {
                $this->giveUp($source);

                return;
            }

            $this->release(self::WAIT_SECONDS);

            return;
        }

        // A deletion ends within minutes, one way or the other, so this has no limit of its own.
        // Giving up here would leave the server without the backup that was deleted for this one.
        if (! $service->run($server, $source, $this->scheduledFor)) {
            $this->release(self::WAIT_SECONDS);
        }
    }

    /**
     * The schedule or policy as it stands now, or null when it no longer runs on
     * this server.
     */
    private function source(): ?ScheduledBackupSource
    {
        if ($this->trigger === BackupTrigger::SCHEDULE) {
            $schedule = BackupSchedule::query()
                ->whereKey($this->sourceId)
                ->where('server_id', $this->server->id)
                ->where('is_enabled', true)
                ->first();

            return $schedule ? ScheduledBackupSource::schedule($schedule) : null;
        }

        $policy = BackupPolicy::query()->whereKey($this->sourceId)->where('is_enabled', true)->first();
        if ($policy === null || ! $policy->covers($this->server)) {
            return null;
        }

        $effective = $policy->effectiveFor(
            BackupPolicyOverride::query()
                ->where('backup_policy_id', $policy->id)
                ->where('server_id', $this->server->id)
                ->first(),
        );

        return $effective->runs() ? ScheduledBackupSource::policy($effective) : null;
    }

    private function giveUp(ScheduledBackupSource $source): void
    {
        $storage = $this->server->backupStorage();
        if ($storage === null) {
            return;
        }

        Backup::create([
            ...$source->attributes($this->scheduledFor),
            'uuid' => Uuid::uuid4()->toString(),
            'server_id' => $this->server->id,
            'storage_id' => $storage->id,
            'name' => $source->backupName($this->scheduledFor),
            'is_locked' => false,
            'size' => 0,
            'error_code' => BackupErrorCode::TIMEOUT,
            'error_message' => 'Another backup of this server was still running.',
            'completed_at' => CarbonImmutable::now(),
        ]);
    }
}
