<?php

namespace App\Support\Backups;

use App\Enums\Server\Backup\BackupTrigger;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\Backup;
use App\Models\BackupSchedule;
use App\Models\Server;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A client schedule or an admin policy, reduced to what taking and rotating its
 * backups on one server needs. Both run the same way from here on.
 */
final readonly class ScheduledBackupSource
{
    public function __construct(
        public BackupTrigger $trigger,
        public int $id,
        public string $name,
        public int $keep,
        public BackupMode $mode,
        public BackupCompressionType $compressionType,
    ) {}

    public static function schedule(BackupSchedule $schedule): self
    {
        return new self(
            trigger: BackupTrigger::SCHEDULE,
            id: $schedule->id,
            name: $schedule->name,
            keep: $schedule->keep,
            mode: $schedule->mode,
            compressionType: $schedule->compression_type,
        );
    }

    public static function policy(EffectiveBackupPolicy $effective): self
    {
        return new self(
            trigger: BackupTrigger::POLICY,
            id: $effective->policy->id,
            name: $effective->policy->name,
            keep: $effective->keep,
            mode: $effective->policy->mode,
            compressionType: $effective->policy->compression_type,
        );
    }

    /** The backups column that points at this source. */
    public function column(): string
    {
        return $this->trigger === BackupTrigger::SCHEDULE ? 'backup_schedule_id' : 'backup_policy_id';
    }

    /**
     * This source's backups on one server.
     *
     * @return HasMany<Backup, Server>
     */
    public function backupsOn(Server $server): HasMany
    {
        return $server->backups()->where($this->column(), $this->id);
    }

    /**
     * Columns every backup this source takes carries.
     *
     * @return array<string, mixed>
     */
    public function attributes(\DateTimeInterface $scheduledFor): array
    {
        return [
            'trigger' => $this->trigger,
            $this->column() => $this->id,
            'scheduled_for' => $scheduledFor,
        ];
    }

    /**
     * "Nightly 2026-12-07 03:00": the source's name, cut to leave room for when
     * it ran, inside the 40 characters a backup name may have.
     */
    public function backupName(\DateTimeInterface $scheduledFor): string
    {
        $when = $scheduledFor->format('Y-m-d H:i');

        return rtrim(mb_substr($this->name, 0, 39 - strlen($when))).' '.$when;
    }
}
