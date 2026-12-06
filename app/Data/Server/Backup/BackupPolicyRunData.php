<?php

namespace App\Data\Server\Backup;

use App\Models\BackupPolicy;
use Carbon\CarbonImmutable;
use Spatie\LaravelData\Data;

/**
 * How a policy's last run went, counted from the backups that carry its time.
 *
 * Servers whose client moved the policy to a time of their own run apart from
 * it and are not in these counts.
 */
class BackupPolicyRunData extends Data
{
    public function __construct(
        public CarbonImmutable $ranAt,
        public int $total,
        public int $failed,
        public int $running,
    ) {}

    public static function forPolicy(BackupPolicy $policy): ?self
    {
        if ($policy->last_run_at === null) {
            return null;
        }

        $counts = $policy->backups()
            ->where('scheduled_for', $policy->last_run_at)
            ->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw('sum(case when completed_at is not null and error_code is not null then 1 else 0 end) as failed')
            ->selectRaw('sum(case when completed_at is null then 1 else 0 end) as running')
            ->first();

        return new self(
            ranAt: $policy->last_run_at,
            total: (int) $counts->total,
            failed: (int) $counts->failed,
            running: (int) $counts->running,
        );
    }
}
