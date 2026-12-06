<?php

namespace App\Support\Backups;

use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use Carbon\CarbonImmutable;

/**
 * A backup policy as it applies to one server, once the client's override has
 * been weighed against what the admin allows. See BackupPolicy::effectiveFor().
 */
final readonly class EffectiveBackupPolicy
{
    public function __construct(
        public BackupPolicy $policy,
        public ?BackupPolicyOverride $override,
        public BackupCadence $cadence,
        public int $keep,
        public bool $isChanged,
        public bool $isEnabled,
        public ?CarbonImmutable $nextRunAt,
    ) {}

    /** Whether it backs the server up at all: the admin has it on and the client has not turned it off. */
    public function runs(): bool
    {
        return $this->policy->is_enabled && $this->isEnabled;
    }
}
