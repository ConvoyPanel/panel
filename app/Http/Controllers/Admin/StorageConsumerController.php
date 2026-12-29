<?php

namespace App\Http\Controllers\Admin;

use App\Data\Storage\StorageConsumerData;
use App\Data\Storage\StorageConsumersData;
use App\Enums\Admin\AdminPermission;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Support\Admin\AdminPermissions;
use Illuminate\Http\Request;
use Spatie\LaravelData\DataCollection;

/**
 * What is occupying a storage, so an operator can act on it rather than just
 * read a percentage.
 *
 * Sizes come straight off the models, in bytes.
 *
 * Largest first in each group: the reason anyone opens this is to find what to
 * remove.
 */
class StorageConsumerController extends Controller
{
    public function __invoke(Request $request, Storage $storage)
    {
        return new StorageConsumersData(
            servers: $this->servers($storage, AdminPermissions::heldBy($request, AdminPermission::USERS_READ)),
            backups: $this->backups($storage),
            restorableBackups: Backup::query()->where('storage_id', $storage->id)->successful()->count(),
            restorableBackupServers: Backup::query()->where('storage_id', $storage->id)->successful()->distinct()->count('server_id'),
        );
    }

    /**
     * Servers by the space their disks take *on this storage*.
     *
     * Summed from `server_disks` rather than counted from `servers`, because a
     * server can keep its boot disk on one storage and a data disk on another --
     * listing the whole server against both would double-count it.
     */
    /**
     * @param  array<int, StorageConsumerData>  $rows
     * @return DataCollection<int, StorageConsumerData>
     */
    private function collect(array $rows): DataCollection
    {
        return StorageConsumerData::collect($rows, DataCollection::class);
    }

    /** @return DataCollection<int, StorageConsumerData> */
    private function servers(Storage $storage, bool $withOwners): DataCollection
    {
        $disks = ServerDisk::query()
            ->where('storage_id', $storage->id)
            ->with('server.user')
            ->get()
            ->groupBy('server_id');

        $rows = $disks
            ->map(function ($group) use ($withOwners) {
                /** @var ServerDisk $first */
                $first = $group->first();

                // server_id is a non-nullable FK that cascades on delete, so a disk
                // outliving its server is not a state the table can be in.
                $server = $first->server;

                return new StorageConsumerData(
                    id: $server->id,
                    routeKey: $server->uuid,
                    nodeId: $server->node_id,
                    name: $server->name,
                    size: (int) $group->sum('size'),
                    owner: $withOwners ? $server->user->email : null,
                    detail: 'vmid '.$server->vmid,
                    // Deleting a server is offered, but the dialog makes the
                    // operator type its name -- see the client.
                    deletable: true,
                );
            })
            ->sortByDesc(fn (StorageConsumerData $row): int => $row->size)
            ->values()
            ->all();

        return $this->collect($rows);
    }

    /** @return DataCollection<int, StorageConsumerData> */
    private function backups(Storage $storage): DataCollection
    {
        $rows = Backup::query()
            ->where('storage_id', $storage->id)
            ->with('server')
            ->get()
            ->map(fn (Backup $backup): StorageConsumerData => new StorageConsumerData(
                id: $backup->id,
                routeKey: $backup->uuid,
                nodeId: $backup->server->node_id,
                name: $backup->name,
                size: $backup->countedSize(),
                owner: $backup->server->name,
                detail: $backup->completed_at?->diffForHumans(),
                // A locked backup is locked for a reason, and one that runs has no
                // file yet; saying so on the row beats offering a button that fails.
                deletable: ! $backup->is_locked && $backup->completed_at !== null,
            ))
            ->sortByDesc(fn (StorageConsumerData $row): int => $row->size)
            ->values()
            ->all();

        return $this->collect($rows);
    }
}
