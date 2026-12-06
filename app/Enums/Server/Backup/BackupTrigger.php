<?php

namespace App\Enums\Server\Backup;

/**
 * What started a backup.
 *
 * Stored next to the schedule and policy keys rather than derived from them:
 * those are nulled when the schedule is deleted, and a backup it took is still
 * not one somebody made by hand.
 */
enum BackupTrigger: string
{
    case MANUAL = 'manual';
    case SCHEDULE = 'schedule';
    case POLICY = 'policy';
}
