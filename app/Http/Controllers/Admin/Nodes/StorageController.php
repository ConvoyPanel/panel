<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Cluster\StorageResourceData;
use App\Data\Node\Storage\StorageData;
use App\Data\Storage\StorageEloquentData;
use App\Enums\Admin\AdminPermission;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Node\StorageInUseException;
use App\Facades\Audit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Nodes\Storages\DeleteStorageRequest;
use App\Http\Requests\Admin\Nodes\Storages\StorageRequest;
use App\Http\Requests\Admin\Nodes\Storages\UpdateBackupOrderRequest;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Server;
use App\Models\Storage;
use App\Models\StorageToNode;
use App\Services\Backups\BackupStorageConfigService;
use App\Services\Nodes\ClusterIdentityService;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Support\Admin\AdminPermissions;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Spatie\LaravelData\DataCollection;
use Throwable;

class StorageController extends Controller
{
    public function __construct(
        private ProxmoxResourceClient $client,
        private ClusterIdentityService $clusterIdentity,
        private BackupStorageConfigService $backupStorageConfig,
        private ConnectionInterface $connection,
    ) {}

    public function index(Node $node)
    {
        return $this->toData(
            $node,
            $node->storages()->withUsageSums($node)->orderBy('id', 'desc')->get(),
        );
    }

    /**
     * The storages Proxmox has on this node, from the figures it keeps rather
     * than from the storages themselves: one that hangs would keep the call,
     * and a pvedaemon worker with it.
     *
     * @throws RequestException
     */
    public function fetchFromProxmox(Node $node)
    {
        return StorageData::collect($this->reported($node)->values()->all(), DataCollection::class);
    }

    /**
     * @return SupportCollection<string, StorageData>
     *
     * @throws RequestException
     */
    private function reported(Node $node): SupportCollection
    {
        return $this->client->setNode($node)->getResourceSnapshot()->storages
            ->filter(fn (StorageResourceData $storage): bool => $storage->nodeName === $node->name)
            ->map(fn (StorageResourceData $storage): StorageData => StorageData::fromResource($storage))
            ->keyBy(fn (StorageData $storage): string => $storage->name);
    }

    /**
     * @throws Throwable
     */
    public function store(StorageRequest $request, Node $node)
    {
        // What the storage may hold comes from the node, not the request. The
        // form used to submit six tick boxes for it; PVE already publishes the
        // answer, and the poll keeps it current from here on.
        try {
            $reported = $this->reported($node)->get($request->string('name')->toString());
        } catch (RequestException|ConnectionException) {
            $reported = null;
        }

        // A definition is filed once per scope, so the node's scope has to be
        // known. It normally is (registration polls the node immediately);
        // when it is not, resolve on the spot rather than filing the row
        // somewhere it would have to be migrated out of.
        $cluster = $node->cluster ?? $this->clusterIdentity->resolve($node);

        if ($cluster === null) {
            throw RefusedException::unprocessable(
                'cluster_unknown',
                __('Convoy could not reach this node to determine which cluster it is in. Check connectivity and try again.'),
            );
        }

        $storage = $this->connection->transaction(function () use ($request, $node, $reported, $cluster) {
            // Attach-or-create: registering `ceph-vm` through a second node is
            // a statement about that node, not a second pool. The scope's
            // unique (cluster_id, name) makes creating a duplicate impossible
            // even if two registrations race.
            $storage = Storage::query()->firstOrCreate(
                [
                    'cluster_id' => $cluster->id,
                    'name' => $request->string('name')->toString(),
                ],
                [
                    ...$request->validated(),
                    // PVE's content list, verbatim. What the storage can hold
                    // is read off it, so there is one place for the answer to
                    // live and no way for a projection of it to drift.
                    'pve_content' => $reported?->content,
                    'pve_type' => $reported?->type,
                ],
            );

            StorageToNode::query()->firstOrCreate([
                'storage_id' => $storage->id,
                'node_id' => $node->id,
            ], $reported?->online ? [
                'discovered_total' => $reported->total,
                'discovered_used' => $reported->used,
                'discovered_at' => now(),
            ] : []);

            // A local storage another node registered first: the definition is
            // shared, but this node's disk and the limits given for it aren't.
            if (! $storage->wasRecentlyCreated && ($storage->isLocal() || $reported?->isSharable === false)) {
                $storage->setSettingsOn($node, $request->safe()->only(StorageToNode::SETTINGS));
            }

            return $storage;
        });

        if ($storage->pve_type === 'pbs') {
            $this->backupStorageConfig->record($storage);
        }

        Audit::record(
            AuditEvent::ADMIN_NODE_STORAGE_CREATED,
            subject: $node,
            properties: ['name' => $storage->name, 'stores_backups' => $storage->stores_backups],
        );

        return StorageEloquentData::fromModel(
            $node->storages()->withUsageSums($node)->find($storage->id) ?? $storage,
            $node,
        );
    }

    /**
     * @throws Throwable
     */
    public function update(StorageRequest $request, Node $node, Storage $storage)
    {
        $this->connection->transaction(function () use ($request, $node, $storage) {
            // The page is one node's. On a local storage that other nodes have
            // too, its limits are for this node's disk.
            $isPerNode = $storage->isLocal() && ($storage->nodes()->count() > 1 || $storage->nodes()->wherePivot('has_own_settings', true)->exists());

            $storage->update($isPerNode
                ? $request->safe()->except(StorageToNode::SETTINGS)
                : $request->validated());

            $changed = $storage->getChangedAttributeNames();

            if ($isPerNode) {
                $changed = [...$changed, ...$storage->setSettingsOn($node, $request->safe()->only(StorageToNode::SETTINGS))];
            }

            // Nothing here assigns a backup order any more. It used to be
            // granted when the operator first ticked "stores backups", but that
            // box is gone -- content comes from Proxmox now -- and the pivot
            // sorts on creation, so a backup-capable storage already has one by
            // the time it can be edited.

            Audit::record(
                AuditEvent::ADMIN_NODE_STORAGE_UPDATED,
                subject: $node,
                properties: ['name' => $storage->name, 'changed' => $changed],
            );
        });

        return StorageEloquentData::fromModel(
            $node->storages()->withUsageSums($node)->find($storage->id) ?? $storage,
            $node,
        );
    }

    public function updateBackupOrder(UpdateBackupOrderRequest $request, Node $node)
    {
        /*
         * Written per node rather than through `setNewOrder()`, which matches on
         * `storage_id` alone: a storage mounted by several nodes would have its
         * order rewritten on all of them by a drag performed on one. Backup
         * order is a property of "this node's preference", not of the storage.
         */
        $this->connection->transaction(function () use ($request, $node) {
            foreach ($request->array('ids') as $position => $storageId) {
                StorageToNode::query()
                    ->where('storage_id', $storageId)
                    ->where('node_id', $node->id)
                    ->update(['backup_order' => $position + 1]);
            }

            Audit::record(
                AuditEvent::ADMIN_NODE_STORAGE_BACKUP_ORDER_UPDATED,
                subject: $node,
                properties: ['order' => $request->array('ids')],
            );
        });

        return $this->toData(
            $node,
            $node->storages()->withUsageSums($node)->orderBy('id', 'desc')->get(),
        );
    }

    /**
     * With `delete_backups`, a storage goes together with the backups on it. They only leave Convoy,
     * their files aren't touched. That takes the permission that deleting them one by one takes.
     */
    public function destroy(DeleteStorageRequest $request, Node $node, Storage $storage)
    {
        abort_unless(
            $node->storages()->whereKey($storage->getKey())->exists(),
            404,
        );

        /*
         * Detach rather than delete when other nodes still reach this storage.
         * Removing it from one node's list is not a statement about the pool
         * itself, and deleting the row would silently take it off every other
         * node that was using it.
         */
        $detachedOnly = $storage->nodes()->count() > 1;

        // Convoy finds a server's disk through this record. Without it a move, a resize or a
        // delete would act on the wrong storage or on none.
        $servers = Server::query()
            ->where(fn (Builder $query) => $query
                ->where('storage_id', $storage->id)
                ->orWhereHas('disks', fn (Builder $disks) => $disks->where('storage_id', $storage->id)))
            ->when($detachedOnly, fn (Builder $query) => $query->where('node_id', $node->id))
            ->orderBy('name')
            ->get();

        if ($servers->isNotEmpty()) {
            throw new StorageInUseException($servers);
        }

        // Another node still has it, so its backups stay.
        $backups = $detachedOnly ? 0 : Backup::query()->where('storage_id', $storage->id)->successful()->count();

        if (! $detachedOnly && Backup::query()->where('storage_id', $storage->id)->running()->exists()) {
            throw RefusedException::conflict('backup_in_progress', __('A backup to this storage is running. Wait for it to finish or fail.'));
        }

        if ($backups > 0 && ! $request->boolean('delete_backups')) {
            throw RefusedException::conflict('storage_has_backups', trans_choice(
                ':count backup is on this storage and would be removed from Convoy too. Send `delete_backups` to confirm.|:count backups are on this storage and would be removed from Convoy too. Send `delete_backups` to confirm.',
                $backups,
            ));
        }

        if ($backups > 0) {
            AdminPermissions::require($request, AdminPermission::SERVERS_MANAGE);
        }

        if ($detachedOnly) {
            $storage->nodes()->detach($node->id);
        } else {
            $storage->delete();
        }

        // Two materially different outcomes behind one endpoint: detaching leaves the pool intact
        // for other nodes, deleting does not. The log has to say which happened.
        Audit::record(
            AuditEvent::ADMIN_NODE_STORAGE_DELETED,
            subject: $node,
            properties: [
                'name' => $storage->name,
                'detached_only' => $detachedOnly,
                ...($backups > 0 ? ['backups' => $backups] : []),
            ],
        );

        return response()->noContent();
    }

    /**
     * @param  Collection<int, Storage>  $storages
     * @return DataCollection<int, StorageEloquentData>
     */
    private function toData(Node $node, Collection $storages): DataCollection
    {
        // Eager-loaded so naming the other nodes costs one query, not one per row.
        $storages->loadMissing('nodes');

        return StorageEloquentData::collect(
            $storages->map(fn (Storage $storage): StorageEloquentData => StorageEloquentData::fromModel($storage, $node))->all(),
            DataCollection::class,
        );
    }
}
