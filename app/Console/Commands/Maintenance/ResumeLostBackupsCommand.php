<?php

namespace App\Console\Commands\Maintenance;

use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use Illuminate\Console\Command;

/**
 * Follows backups again whose job was lost, such as after Redis lost its queue.
 * {@see MonitorBackupJob} is unique, so this does nothing for a backup that still has one.
 */
class ResumeLostBackupsCommand extends Command
{
    protected $signature = 'maintenance:resume-lost-backups';

    protected $description = 'Ask Proxmox about unfinished backups whose background job was lost.';

    public function handle(): void
    {
        Backup::query()
            ->whereNull('completed_at')
            ->whereNotNull('task_upid')
            ->where('created_at', '<=', now()->subMinutes(5))
            ->each(fn (Backup $backup) => MonitorBackupJob::dispatch($backup, $backup->task_upid));
    }
}
