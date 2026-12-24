<?php

namespace App\Jobs\Backup;

use App\Models\Storage;
use App\Services\Backups\BackupArchiveCheckService;
use App\Services\Backups\BackupStorageConfigService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Looks for the archives of one storage's backups. One job each, so a slow one holds up no other. */
class CheckBackupArchivesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** The next hour asks again. */
    public int $tries = 1;

    /** A backup server with thousands of snapshots takes its time to list them. */
    public int $timeout = 300;

    public function __construct(protected int $storageId) {}

    public function handle(BackupArchiveCheckService $service, BackupStorageConfigService $config): void
    {
        $storage = Storage::find($this->storageId);

        if ($storage !== null) {
            $config->record($storage);
            $service->check($storage);
        }
    }
}
