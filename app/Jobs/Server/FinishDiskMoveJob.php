<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\ServerDisk;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Servers\DiskMoveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\FailOnException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Waits for Proxmox to finish copying a disk to its new storage, then points the disk at it. A
 * failed copy leaves the disk where it was; Proxmox only removes the old volume after a copy
 * that worked.
 */
class FinishDiskMoveJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function __construct(
        #[WithoutRelations]
        public ServerDisk $disk,
        public string $upid,
    ) {}

    public function middleware(): array
    {
        return [new FailOnException([GuestIdentityException::class]), new ExpiringWithoutOverlapping("disk-move-{$this->disk->id}", $this->timeout)];
    }

    public function handle(ProxmoxActivityClient $activity, DiskMoveService $moves): void
    {
        $disk = $this->disk->fresh(['server.node', 'movingToStorage']);

        if ($disk === null || ! $disk->isMoving()) {
            return;
        }

        $task = $activity->setServer($disk->server)->getStatus($this->upid);

        if ($task->status === TaskStatus::RUNNING) {
            $this->release(5);

            return;
        }

        if ($task->exitStatus === null || $task->exitStatus instanceof TaskExitStatus) {
            $moves->finish($disk->server, $disk, $disk->movingToStorage);

            return;
        }

        Log::warning('A disk move failed; the disk stays on its storage', [
            'server_id' => $disk->server_id,
            'disk' => $disk->interface,
            'to' => $disk->movingToStorage?->name,
            'reason' => $task->exitStatus,
        ]);

        $disk->update(['moving_to_storage_id' => null]);
    }

    /** Given up on: the disk is no longer shown as moving. */
    public function failed(?Throwable $exception): void
    {
        $this->disk->fresh()?->update(['moving_to_storage_id' => null]);
    }
}
