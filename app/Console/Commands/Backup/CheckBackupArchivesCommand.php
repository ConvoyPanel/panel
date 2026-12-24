<?php

namespace App\Console\Commands\Backup;

use App\Jobs\Backup\CheckBackupArchivesJob;
use App\Models\Storage;
use Illuminate\Console\Command;

class CheckBackupArchivesCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'backups:check-archives';

    /**
     * @var string
     */
    protected $description = 'Record which finished backups no longer have an archive on their storage.';

    public function handle(): int
    {
        Storage::query()->whereHas('backups')->orWhere('pve_type', 'pbs')->each(
            fn (Storage $storage) => CheckBackupArchivesJob::dispatch($storage->id),
        );

        return Command::SUCCESS;
    }
}
