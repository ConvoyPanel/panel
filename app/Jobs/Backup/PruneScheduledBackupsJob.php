<?php

namespace App\Jobs\Backup;

use App\Models\Backup;
use App\Services\Backups\BackupRetentionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Applies a schedule's keep count once one of its backups has finished.
 *
 * Its own job rather than a step of MonitorBackupJob: deleting archives is a
 * round of Proxmox calls that can fail on its own, and a failure there must not
 * make the monitor think the backup itself went wrong.
 */
class PruneScheduledBackupsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        #[WithoutRelations]
        public Backup $backup,
    ) {}

    public function handle(BackupRetentionService $retention): void
    {
        $retention->prune($this->backup);
    }
}
