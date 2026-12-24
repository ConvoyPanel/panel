<?php

namespace App\Services\Servers;

use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\ServerDisksBusyException;
use App\Jobs\Server\FinishDiskMoveJob;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Proxmox\Server\ProxmoxDiskClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Moves a disk to another storage on the server's node.
 *
 * Proxmox copies the volume while the guest runs and removes the old one when the copy is done,
 * which can take a while for a large disk. So the move is started here, the disk is marked with
 * where it's going, and {@see FinishDiskMoveJob} points it at the new storage once the task ends.
 */
class DiskMoveService
{
    public function __construct(private ProxmoxDiskClient $disks) {}

    /**
     * @throws ServerDisksBusyException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function start(Server $server, ServerDisk $disk, Storage $storage): void
    {
        ServerDisksBusyException::throwIfBusy($server);

        // Not built yet: there is nothing to copy, and the build makes it on the new storage.
        if ($disk->interface === null || ! $server->hasGuest()) {
            $this->finish($server, $disk, $storage);

            return;
        }

        $upid = $this->disks->setServer($server)->move($disk->interface, $storage->name);

        $disk->update(['moving_to_storage_id' => $storage->id]);

        FinishDiskMoveJob::dispatch($disk, $upid);
    }

    /** Points the disk, and the server when it's the primary disk, at the new storage. */
    public function finish(Server $server, ServerDisk $disk, Storage $storage): void
    {
        $disk->update(['storage_id' => $storage->id, 'moving_to_storage_id' => null]);

        // The server's own storage is the one its primary disk is on.
        if ($disk->is_primary) {
            $server->update(['storage_id' => $storage->id]);
        }
    }
}
