<?php

namespace App\Services\Backups;

use App\Models\Backup;
use App\Models\BackupPolicyOverride;
use App\Support\Backups\ScheduledBackupSource;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps a schedule's or policy's backups on a server to its keep count.
 *
 * Runs after one of its backups succeeds, never before: until the new one
 * exists, the oldest is still the newest good copy of something. Locked backups
 * are the client saying "not this one", so they are neither deleted nor counted.
 * Failed runs older than the newest success are dropped too; a later success
 * answers them, and a failed row holds no archive.
 */
class BackupRetentionService
{
    public function __construct(private BackupDeletionService $deletionService) {}

    public function prune(Backup $backup): void
    {
        $source = $this->sourceOf($backup);
        if ($source === null) {
            return;
        }

        $server = $backup->server;

        $successful = $source->backupsOn($server)
            ->successful()
            ->where('is_locked', false)
            ->latest('completed_at')
            ->latest('id')
            ->get();

        foreach ($successful->slice($source->keep) as $surplus) {
            try {
                $this->deletionService->handle($surplus);
            } catch (Throwable $exception) {
                // The next run tries again; one stuck archive must not keep the
                // rest of the surplus around.
                Log::warning('Could not delete a scheduled backup past its keep count.', [
                    'backup' => $surplus->uuid,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $newest = $successful->first();
        if ($newest !== null) {
            $source->backupsOn($server)
                ->failed()
                ->where('completed_at', '<', $newest->completed_at)
                ->delete();
        }
    }

    private function sourceOf(Backup $backup): ?ScheduledBackupSource
    {
        if ($backup->schedule !== null) {
            return ScheduledBackupSource::schedule($backup->schedule);
        }

        if ($backup->policy !== null) {
            $override = BackupPolicyOverride::query()
                ->where('backup_policy_id', $backup->policy->id)
                ->where('server_id', $backup->server_id)
                ->first();

            return ScheduledBackupSource::policy($backup->policy->effectiveFor($override));
        }

        return null;
    }
}
