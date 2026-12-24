<?php

namespace App\Jobs\Backup;

use App\Exceptions\Service\Backup\BackupDeletionRefusedException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Models\Backup;
use App\Models\Node;
use App\Services\Backups\BackupArchiveService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Support\Backups\BackupDeletionProgress;
use App\Support\Backups\BackupThrottle;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Throwable;

use function now;

/** Drops the panel's record of a backup once Proxmox has deleted its archive. */
class WaitUntilBackupIsDeletedJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Nothing is left to do for a backup that went another way meanwhile. */
    public bool $deleteWhenMissingModels = true;

    /**
     * The task that deletes it and the node it runs on. Not promoted, so a payload queued before
     * these existed reads null (see QueuedJobSignatures).
     */
    public ?string $upid = null;

    public ?int $nodeId = null;

    public function retryUntil(): Carbon
    {
        return now()->addMinutes(15);
    }

    public function __construct(
        #[WithoutRelations]
        public Backup $backup,
        ?string $upid = null,
        ?int $nodeId = null,
    ) {
        $this->upid = $upid;
        $this->nodeId = $nodeId;
    }

    /**
     * @throws BackupStorageUnavailableException
     */
    public function handle(BackupArchiveService $archives, ProxmoxTaskWatcher $tasks): void
    {
        $node = $this->nodeId === null ? null : Node::query()->find($this->nodeId);
        $task = $node === null || $this->upid === null ? null : $tasks->finished($node, $this->upid);

        $reason = $task === null ? null : $tasks->failureReason($task);

        $isGone = match (true) {
            $task === null => $this->isUnlisted($archives, hasTask: $node !== null && $this->upid !== null),
            $reason === null => true,
            default => $archives->wasGone($this->backup, $reason),
        };

        if ($isGone) {
            BackupThrottle::remember($this->backup);
            $this->backup->delete();

            return;
        }

        if ($reason !== null) {
            $this->fail(new BackupDeletionRefusedException($reason));

            return;
        }

        $this->release(3);
    }

    public function failed(?Throwable $exception): void
    {
        BackupDeletionProgress::fail($this->backup);
    }

    /**
     * Whether the storage no longer lists it, which is all there is to go by without the task's
     * answer.
     *
     * @throws BackupStorageUnavailableException
     */
    private function isUnlisted(BackupArchiveService $archives, bool $hasTask): bool
    {
        // It may never have been listed, so the task has to tell.
        if ($hasTask && $archives->mayBeUnlisted($this->backup)) {
            return false;
        }

        return $archives->locate($this->backup) === null;
    }
}
