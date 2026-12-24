<?php

namespace App\Support\Backups;

use App\Jobs\Backup\WaitUntilBackupIsDeletedJob;
use App\Models\Backup;
use Illuminate\Support\Facades\Cache;

/**
 * How the deletion of an archive goes that took longer than a request waits. Until then the
 * backup keeps its record, so nothing else tells it from one that stays.
 */
final class BackupDeletionProgress
{
    private const RUNNING = 'running';

    private const FAILED = 'failed';

    /** Longer than {@see WaitUntilBackupIsDeletedJob} follows one. */
    private const RUNNING_MINUTES = 20;

    /** Long enough for a scheduled backup that waits for it to see it. */
    private const FAILED_MINUTES = 10;

    public static function start(Backup $backup): void
    {
        Cache::put(self::key($backup), self::RUNNING, now()->addMinutes(self::RUNNING_MINUTES));
    }

    public static function fail(Backup $backup): void
    {
        Cache::put(self::key($backup), self::FAILED, now()->addMinutes(self::FAILED_MINUTES));
    }

    public static function isRunning(Backup $backup): bool
    {
        return Cache::get(self::key($backup)) === self::RUNNING;
    }

    public static function hasFailed(Backup $backup): bool
    {
        return Cache::get(self::key($backup)) === self::FAILED;
    }

    private static function key(Backup $backup): string
    {
        return "backups:deletion:{$backup->id}";
    }
}
