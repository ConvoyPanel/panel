<?php

namespace App\Data\Server\Backup;

use App\Enums\Server\Backup\BackupFrequency;
use App\Enums\Server\Backup\BackupTrigger;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Models\BackupSchedule;
use App\Support\Backups\EffectiveBackupPolicy;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;

/**
 * One row of a server's Schedules list: the client's own schedule, or an admin
 * policy as it applies to this server.
 *
 * Both kinds share the shape so the list is one table. The `can*` flags say
 * what the client may do with the row; on their own schedule, everything.
 */
class BackupScheduleData extends Data
{
    /**
     * @param  list<int>  $weekdays
     */
    public function __construct(
        public string $uuid,
        public BackupTrigger $kind,
        public string $name,
        public BackupFrequency $frequency,
        #[LiteralTypeScriptType('number[]')]
        public array $weekdays,
        public ?int $dayOfMonth,
        public string $time,
        public int $keep,
        /** Its backups that count toward the server's limit now, at most `keep` once it runs. */
        public int $existing,
        public BackupMode $mode,
        public BackupCompressionType $compressionType,
        public bool $isEnabled,
        public bool $isChanged,
        public bool $canChange,
        public bool $canDisable,
        public ?CarbonImmutable $nextRunAt,
        public ?CarbonImmutable $lastRunAt,
    ) {}

    public static function fromSchedule(BackupSchedule $schedule, int $existing): self
    {
        return new self(
            uuid: $schedule->uuid,
            kind: BackupTrigger::SCHEDULE,
            name: $schedule->name,
            frequency: $schedule->frequency,
            weekdays: $schedule->weekdays ?? [],
            dayOfMonth: $schedule->day_of_month,
            time: $schedule->time,
            keep: $schedule->keep,
            existing: $existing,
            mode: $schedule->mode,
            compressionType: $schedule->compression_type,
            isEnabled: $schedule->is_enabled,
            isChanged: false,
            canChange: true,
            canDisable: true,
            nextRunAt: $schedule->is_enabled ? $schedule->next_run_at : null,
            lastRunAt: $schedule->last_run_at,
        );
    }

    public static function fromPolicy(EffectiveBackupPolicy $effective, int $existing): self
    {
        $policy = $effective->policy;
        $cadence = $effective->cadence;

        return new self(
            uuid: $policy->uuid,
            kind: BackupTrigger::POLICY,
            name: $policy->name,
            frequency: $cadence->frequency,
            weekdays: $cadence->weekdays,
            dayOfMonth: $cadence->dayOfMonth,
            time: $cadence->time,
            keep: $effective->keep,
            existing: $existing,
            mode: $policy->mode,
            compressionType: $policy->compression_type,
            isEnabled: $effective->isEnabled,
            isChanged: $effective->isChanged,
            canChange: $policy->clients_can_change,
            canDisable: $policy->clients_can_disable,
            nextRunAt: $effective->nextRunAt,
            lastRunAt: $effective->isChanged ? $effective->override?->last_run_at : $policy->last_run_at,
        );
    }
}
