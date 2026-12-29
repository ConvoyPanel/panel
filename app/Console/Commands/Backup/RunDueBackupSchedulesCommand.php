<?php

namespace App\Console\Commands\Backup;

use App\Enums\Server\Backup\BackupTrigger;
use App\Jobs\Backup\RunScheduledBackupJob;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\BackupSchedule;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Starts every backup schedule and policy whose next run has come.
 *
 * Each row's next run moves on before its jobs go out. The other order risks a
 * row that cannot be saved (bad data, a validation rule tightened later) being
 * found due again next minute, and the minute after, taking a backup each time.
 * A run lost to a crash between the two is the cheaper failure.
 *
 * A run missed while the scheduler was down happens once, when it is back, and
 * the cadence carries on from there: a week of downtime is one catch-up backup,
 * not seven.
 */
class RunDueBackupSchedulesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'backups:run-schedules';

    /**
     * @var string
     */
    protected $description = 'Start the backup schedules and backup policies that have come due.';

    public function handle(): int
    {
        $now = CarbonImmutable::now();
        // Every backup of one run carries this, which is what lets the policy
        // list count how many of them failed.
        $runAt = $now->startOfMinute();

        $this->runSchedules($now, $runAt);
        $this->runPolicies($now, $runAt);
        $this->runChangedPolicies($now, $runAt);

        return Command::SUCCESS;
    }

    private function runSchedules(CarbonImmutable $now, CarbonImmutable $runAt): void
    {
        BackupSchedule::query()
            ->where('is_enabled', true)
            ->where('next_run_at', '<=', $now)
            ->with('server')
            ->lazyById()
            ->each(function (BackupSchedule $schedule) use ($runAt): void {
                if (! $this->advance($schedule, $runAt)) {
                    return;
                }

                RunScheduledBackupJob::dispatch($schedule->server, BackupTrigger::SCHEDULE, $schedule->id, $runAt);
            });
    }

    private function runPolicies(CarbonImmutable $now, CarbonImmutable $runAt): void
    {
        BackupPolicy::query()
            ->where('is_enabled', true)
            ->where('next_run_at', '<=', $now)
            ->lazyById()
            ->each(function (BackupPolicy $policy) use ($runAt): void {
                if (! $this->advance($policy, $runAt)) {
                    return;
                }

                $overrides = $policy->overrides()->get()->keyBy('server_id');

                $policy->serversInScope()
                    ->whereNull('suspended_at')
                    // A limit of 0 is backups switched off for that server.
                    ->where('backup_count_limit', '!=', 0)
                    ->lazyById()
                    ->each(function (Server $server) use ($policy, $overrides, $runAt): void {
                        $effective = $policy->effectiveFor($overrides->get($server->id));

                        // Turned off by the client, or running on its own clock.
                        if (! $effective->isEnabled || $effective->isChanged) {
                            return;
                        }

                        RunScheduledBackupJob::dispatch($server, BackupTrigger::POLICY, $policy->id, $runAt);
                    });
            });
    }

    /**
     * Servers whose client moved a policy to a time of their own.
     */
    private function runChangedPolicies(CarbonImmutable $now, CarbonImmutable $runAt): void
    {
        BackupPolicyOverride::query()
            ->whereNotNull('frequency')
            ->where('next_run_at', '<=', $now)
            ->whereHas('policy', fn (Builder $query) => $query
                ->where('is_enabled', true)
                ->where('clients_can_change', true))
            ->with(['policy', 'server'])
            ->lazyById()
            ->each(function (BackupPolicyOverride $override) use ($runAt): void {
                if (! $this->advance($override, $runAt)) {
                    return;
                }

                if (! $override->policy->effectiveFor($override)->isEnabled) {
                    return;
                }

                RunScheduledBackupJob::dispatch($override->server, BackupTrigger::POLICY, $override->backup_policy_id, $runAt);
            });
    }

    /**
     * Move a row on to its next run. False when it could not be saved, in which
     * case it does not run either; see the class docblock.
     */
    private function advance(BackupSchedule|BackupPolicy|BackupPolicyOverride $row, CarbonImmutable $runAt): bool
    {
        try {
            $row->forceFill([
                'last_run_at' => $runAt,
                'next_run_at' => $row->cadence()->nextAfter($runAt),
            ])->save();
        } catch (Throwable $exception) {
            Log::error('Could not advance a backup schedule; skipping this run.', [
                'type' => $row::class,
                'id' => $row->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }
}
