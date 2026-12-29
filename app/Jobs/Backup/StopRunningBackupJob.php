<?php

namespace App\Jobs\Backup;

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use App\Services\Backups\BackupArchiveService;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Ends a backup of a server that is being deleted, and has its archive deleted if it still got
 * finished. Proxmox removes what it wrote of one that is stopped.
 */
class StopRunningBackupJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Polls of about three seconds that {@see MonitorBackupJob} has to record how it ended. */
    private const POLLS_FOR_THE_OUTCOME = 20;

    public bool $deleteWhenMissingModels = true;

    public int $timeout = 60;

    public function __construct(
        #[WithoutRelations]
        public Backup $backup,
    ) {}

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled];
    }

    public function retryUntil(): Carbon
    {
        return now()->addMinutes(10);
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     * @throws BackupStorageUnavailableException
     */
    public function handle(ProxmoxActivityClient $activity, BackupArchiveService $archives): void
    {
        if ($this->backup->completed_at !== null) {
            if ($this->backup->error_code === null) {
                $this->batch()->add(new DeleteBackupJob($this->backup));
            }

            return;
        }

        $running = $activity->setServer($this->backup->server)->getTasks(source: 'active')
            ->filter(fn (TaskData $task): bool => $task->type === 'vzdump' && $task->endTime === null);

        $running->each(fn (TaskData $task) => $activity->stop($task->uniqueProcessId));

        if ($running->isNotEmpty() || $this->attempts() < self::POLLS_FOR_THE_OUTCOME) {
            $this->release(3);

            return;
        }

        // Nothing is watching the backup any more, which a Redis that lost its data does. The
        // guest and the time say whether there is an archive.
        if ($archives->locate($this->backup) !== null) {
            $this->batch()->add(new DeleteBackupJob($this->backup));
        }
    }
}
