<?php

namespace App\Enums\Server\Backup;

/**
 * How often a schedule or policy repeats. See App\Support\Backups\BackupCadence.
 */
enum BackupFrequency: string
{
    case DAILY = 'daily';
    case WEEKLY = 'weekly';
    case MONTHLY = 'monthly';
}
