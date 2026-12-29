<?php

namespace App\Jobs\Server;

use App\Console\Commands\Maintenance\ResumeLostBackupsCommand;
use App\Data\Server\Proxmox\Backup\BackupData;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\Backup\BackupErrorCode;
use App\Enums\Server\Backup\BackupTrigger;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Backup\PruneScheduledBackupsJob;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\Backup;
use App\Services\Backups\BackupArchiveService;
use App\Services\Backups\BackupIdentityService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Support\Backups\AddedSize;
use App\Support\Backups\BackupLocation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Sleep;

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

    private const LISTING_ATTEMPTS = 3;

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

    public function handle(ProxmoxActivityClient $client, ProxmoxTaskWatcher $tasks, BackupArchiveService $archives, BackupIdentityService $identity): void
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

        $failure = $tasks->failureReason($task);

        try {
            $archive = $this->findArchive($archives, $this->extractArchiveName($logs), $failure === null ? self::LISTING_ATTEMPTS : 1);
        } catch (RequestException|ConnectionException $e) {
            // Whether a finished backup worked depends on this, so it is asked again.
            if ($failure === null) {
                throw $e;
            }

            $archive = null;
        }

        // The task can also fail after the archive is written, while Proxmox prunes older ones
        // for example. That backup is as good as any.
        if ($archive === null) {
            $this->recordFailure($failure === null
                ? "Proxmox reported a finished backup, but there is no archive of it on {$this->backup->storage->name}."
                : ($this->extractErrorMessage($logs) ?? $failure), isMissing: $failure === null);

            return;
        }

        $this->backup->update([
            'file_name' => $archive->filename,
            'size' => $archive->size,
            'added_size' => $archive->isDeduplicated() ? AddedSize::fromLog($logs, $archive->size) : null,
            'completed_at' => Carbon::now(),
            // One that took so long that it was taken for lost is as good as any.
            'error_code' => null,
            'error_message' => null,
        ]);

        // The hourly check tries both of these again.
        $location = new BackupLocation($this->backup->server->node, $archive);
        rescue(fn (): bool => $identity->record($this->backup, $location));

        if ($this->backup->is_locked) {
            rescue(fn () => $archives->setProtected($location, true));
        }

        if ($this->backup->trigger !== BackupTrigger::MANUAL) {
            PruneScheduledBackupsJob::dispatch($this->backup);
        }
    }

    private function recordFailure(string $message, bool $isMissing): void
    {
        $code = $isMissing ? BackupErrorCode::ARCHIVE_MISSING : BackupErrorCode::classify($message);

        $this->backup->update([
            'error_code' => $code,
            'error_message' => $code === BackupErrorCode::STORAGE_UNREACHABLE
                ? "Couldn't reach {$this->backup->storage->name} from {$this->backup->server->node->display_name}: {$message}"
                : $message,
            'completed_at' => Carbon::now(),
        ]);
    }

    /**
     * What Proxmox lists for the backup, which is also the only place its full size is: a backup
     * server's log only says how much was added.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function findArchive(BackupArchiveService $archives, ?string $name, int $attempts): ?BackupData
    {
        $server = $this->backup->server;

        for ($attempt = 1; ; $attempt++) {
            $listed = $archives->archivesOn($server->node, $this->backup->storage, $server->vmid);
            $archive = $name === null
                ? $archives->identify($server->node, $this->backup, $listed)
                : $listed->first(fn (BackupData $archive): bool => $archive->filename === $name && $archive->isComplete());

            if ($archive !== null || $attempt >= $attempts) {
                return $archive;
            }

            // A network share can take a moment to list a new file.
            Sleep::for(2)->seconds();
        }
    }

    /**
     * The archive's name as vzdump logged it. It names the kind of storage in the same line:
     *
     *     INFO: creating vzdump archive '/mnt/dump/vzdump-qemu-100-2026_12_24-03_00_05.vma.zst'
     *     INFO: creating Proxmox Backup Server archive 'vm/100/2026-12-24T03:00:05Z'
     *
     * A storage plugin puts its own name there. Only a file has a directory to leave out: on a
     * backup server the whole path is the name.
     *
     * @param  iterable<object{text: string}>  $logs
     */
    private function extractArchiveName(iterable $logs): ?string
    {
        foreach ($logs as $log) {
            if (preg_match("/^INFO: creating (.+) archive '(.+)'$/", trim($log->text), $matches) === 1) {
                return $matches[1] === 'vzdump' ? basename($matches[2]) : $matches[2];
            }
        }

        return null;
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
