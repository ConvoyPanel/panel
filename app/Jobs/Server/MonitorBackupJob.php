<?php

namespace App\Jobs\Server;

use App\Console\Commands\Maintenance\ResumeLostBackupsCommand;
use App\Data\Server\Proxmox\Backup\BackupData;
use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use App\Jobs\Backup\PruneScheduledBackupsJob;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\Backup;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class MonitorBackupJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    /** As long as it may run. {@see ResumeLostBackupsCommand} queues it again once its lock is gone. */
    public int $uniqueFor = 86400;

    /**
     * The backup goes with its server, so a server deleted without a purge mid-backup leaves
     * nothing for this job to record.
     */
    public bool $deleteWhenMissingModels = true;

    private const LOG_LINES = 5000;

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function __construct(
        #[WithoutRelations]
        public Backup $backup,
        public string $upid
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->backup->id;
    }

    public function middleware(): array
    {
        return [new ExpiringWithoutOverlapping((string) $this->backup->id, $this->timeout)];
    }

    public function handle(ProxmoxActivityClient $client, ProxmoxBackupClient $backupClient): void
    {
        $task = $client->setServer($this->backup->server)->getStatus($this->upid);

        // A long backup writes a progress line per percent, so the default
        // 100 lines would stop short of the latest one, and of the ERROR line
        // that ends a backup failing late.
        $logs = $client->setServer($this->backup->server)->getLogsByTask($this->upid, limitLinesTo: self::LOG_LINES);

        if ($task->status === TaskStatus::RUNNING) {
            $progress = $this->extractProgress($logs);
            if ($progress !== null && $progress !== $this->backup->progress) {
                $this->backup->update(['progress' => $progress]);
            }

            $this->release(3);

            return;
        }

        // get the filename of the backup (e.g. vzdump-qemu-101-2021_01_01-00_00_00.vma.zstd)
        $fileName = null;
        foreach ($logs as $log) {
            if (preg_match("/INFO: creating vzdump archive '(.+)'/s", $log->text, $matches)) {
                $fileName = basename($matches[1]);
            }
        }

        if ($task->exitStatus === TaskExitStatus::OK) {
            $archives = $backupClient->setServer($this->backup->server)->getBackups($this->backup->storage);
            $archive = collect($archives)->firstWhere(
                'volumeId',
                "{$this->backup->storage->name}:backup/{$fileName}",
            );
            $archiveSize = $archive instanceof BackupData ? $archive->size : 0;

            $this->backup->update([
                'file_name' => $fileName,
                'size' => $archiveSize,
                'completed_at' => Carbon::now(),
            ]);

            if ($this->backup->trigger !== BackupTrigger::MANUAL) {
                PruneScheduledBackupsJob::dispatch($this->backup);
            }
        } else {
            $errorMessage = $this->extractErrorMessage($logs) ?? $task->exitStatus->value;

            $this->backup->update([
                'error_code' => BackupErrorCode::classify($errorMessage),
                'error_message' => $errorMessage,
                'completed_at' => Carbon::now(),
            ]);
        }
    }

    /**
     * The percent on the last progress line of the vzdump log, such as
     * `INFO:  42% (13.4 GiB of 32.0 GiB) in 1m 5s, read: ...`.
     *
     * @param  iterable<object{text: string}>  $logs
     */
    private function extractProgress(iterable $logs): ?int
    {
        $progress = null;
        foreach ($logs as $log) {
            if (preg_match('/^INFO:\s+(\d{1,3})% \(/', $log->text, $matches)) {
                $progress = min((int) $matches[1], 100);
            }
        }

        return $progress;
    }

    /**
     * Pull the first `ERROR:` line out of the vzdump task log, which carries the
     * human-readable failure reason (e.g. "no space left on device").
     *
     * @param  iterable<object{text: string}>  $logs
     */
    private function extractErrorMessage(iterable $logs): ?string
    {
        foreach ($logs as $log) {
            if (preg_match('/ERROR:\s*(.+)/', $log->text, $matches)) {
                return trim($matches[1]);
            }
        }

        return null;
    }
}
