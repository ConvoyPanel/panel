<?php

namespace App\Support\Backups;

use App\Data\Server\Backup\BackupScheduleData;
use App\Models\Backup;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\BackupSchedule;
use App\Models\Server;
use Illuminate\Support\Collection;

/**
 * Everything that backs one server up on a clock: its own schedules and the
 * admin policies that cover it, each as it applies here.
 *
 * Policies an admin has paused are left out. They do nothing, and a row the
 * client can see but nobody on their side can explain is worse than none.
 */
final class ServerBackupSchedules
{
    /** @var Collection<int, BackupSchedule>|null */
    private ?Collection $schedules = null;

    /** @var Collection<int, EffectiveBackupPolicy>|null */
    private ?Collection $policies = null;

    /** @var Collection<int, Backup>|null */
    private ?Collection $existing = null;

    public function __construct(public readonly Server $server) {}

    /** @return Collection<int, BackupSchedule> */
    public function schedules(): Collection
    {
        return $this->schedules ??= $this->server->backupSchedules()->orderBy('name')->orderBy('id')->get();
    }

    /** @return Collection<int, EffectiveBackupPolicy> */
    public function policies(): Collection
    {
        if ($this->policies !== null) {
            return $this->policies;
        }

        $overrides = BackupPolicyOverride::query()
            ->where('server_id', $this->server->id)
            ->get()
            ->keyBy('backup_policy_id');

        return $this->policies = BackupPolicy::query()
            ->where('is_enabled', true)
            ->coveringServer($this->server)
            ->orderBy('name')
            ->orderBy('id')
            ->get()
            ->map(fn (BackupPolicy $policy): EffectiveBackupPolicy => $policy->effectiveFor($overrides->get($policy->id)));
    }

    public function policy(BackupPolicy $policy): ?EffectiveBackupPolicy
    {
        return $this->policies()->first(fn (EffectiveBackupPolicy $effective) => $effective->policy->is($policy));
    }

    /**
     * The list the client sees: policies first, as the floor everything else
     * sits on, then the client's own schedules.
     *
     * @return list<BackupScheduleData>
     */
    public function rows(): array
    {
        return [
            ...$this->policies()->map($this->row(...)),
            ...$this->schedules()->map($this->row(...)),
        ];
    }

    public function row(BackupSchedule|EffectiveBackupPolicy $source): BackupScheduleData
    {
        return $source instanceof BackupSchedule
            ? BackupScheduleData::fromSchedule($source, (int) $this->existing()->where('backup_schedule_id', $source->id)->sum('total'))
            : BackupScheduleData::fromPolicy($source, (int) $this->existing()->where('backup_policy_id', $source->policy->id)->sum('total'));
    }

    /**
     * How many backups of this server each schedule and policy has made that still count.
     *
     * @return Collection<int, Backup>
     */
    private function existing(): Collection
    {
        return $this->existing ??= $this->server->backups()
            ->nonFailed()
            ->select('backup_schedule_id', 'backup_policy_id')
            ->selectRaw('count(*) as total')
            ->groupBy('backup_schedule_id', 'backup_policy_id')
            ->get();
    }

    /**
     * How many of the server's backup slots are spoken for: every running
     * schedule and policy at its full keep count, plus every backup that none
     * of them will ever rotate out (manual ones, and those of schedules that
     * are off or gone).
     *
     * Pass the schedule or policy being edited to leave its own keep count
     * out, so the caller can add the new one and compare against the limit.
     */
    public function committed(BackupSchedule|BackupPolicy|null $excluding = null): int
    {
        $schedules = $this->schedules()->filter(fn (BackupSchedule $schedule) => $schedule->is_enabled);
        $policies = $this->policies()->filter(fn (EffectiveBackupPolicy $effective): bool => $effective->runs());

        $isExcluded = fn ($model): bool => $excluding !== null && $model->is($excluding);

        $kept = $schedules->reject($isExcluded)->sum('keep')
            + $policies->reject(fn (EffectiveBackupPolicy $effective): bool => $isExcluded($effective->policy))->sum('keep');

        $ownedSchedules = $schedules->pluck('id');
        $ownedPolicies = $policies->map(fn (EffectiveBackupPolicy $effective) => $effective->policy->id);

        if ($excluding instanceof BackupSchedule) {
            $ownedSchedules->push($excluding->id);
        } elseif ($excluding instanceof BackupPolicy) {
            $ownedPolicies->push($excluding->id);
        }

        $unowned = $this->server->backups()
            ->nonFailed()
            ->where(fn ($query) => $query
                ->whereNull('backup_schedule_id')
                ->orWhereNotIn('backup_schedule_id', $ownedSchedules->all() ?: [0]))
            ->where(fn ($query) => $query
                ->whereNull('backup_policy_id')
                ->orWhereNotIn('backup_policy_id', $ownedPolicies->all() ?: [0]))
            ->count();

        return $kept + $unowned;
    }

    /**
     * Slots still free for a schedule or policy keep count, or null when the
     * server has no backup limit.
     */
    public function free(BackupSchedule|BackupPolicy|null $excluding = null): ?int
    {
        if ($this->server->backup_count_limit < 0) {
            return null;
        }

        return max(0, $this->server->backup_count_limit - $this->committed($excluding));
    }
}
