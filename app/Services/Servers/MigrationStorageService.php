<?php

namespace App\Services\Servers;

use App\Data\Server\Migration\MigrationStorageData;
use App\Data\Server\Proxmox\Migration\LocalDiskData;
use App\Data\Server\Proxmox\Migration\MigrationPreconditionData;
use App\Enums\Server\MigrationTransport;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Nodes\LiveStorageService;
use App\Services\Nodes\StorageCapacityService;
use Illuminate\Support\Collection;

/**
 * Which storage on the destination a server's disks go to.
 *
 * An Anchor copy restores every disk onto one storage. `qm migrate` leaves the
 * disks that are on a shared storage where they are, and puts each local one on
 * the storage of the same name unless it's told another. So there the pick is
 * for the server's own storage, and for those the destination doesn't have.
 */
class MigrationStorageService
{
    public function __construct(
        private StorageCapacityService $capacity,
        private LiveStorageService $live,
    ) {}

    /**
     * The storages to pick from. Empty when there is nothing to pick.
     *
     * @return Collection<int, MigrationStorageData>
     */
    public function options(Server $server, Node $target, MigrationTransport $transport, MigrationPreconditionData $preconditions): Collection
    {
        $sizes = $this->toPlace($server, $target, $transport, $preconditions);

        if ($sizes->isEmpty()) {
            return new Collection;
        }

        return $this->on($target)->map(function (Storage $storage) use ($server, $target, $transport, $sizes) {
            // Disks that keep the name of their storage may land on this one too.
            $bytes = $sizes->sum() + $this->staying($server, $transport, $sizes)->get($storage->name, 0);

            return new MigrationStorageData(
                id: $storage->id,
                name: $storage->display_name ?? $storage->name,
                freeBytes: $this->live->freeForConvoy($target, $storage),
                refusal: $storage->pivot?->offline_since !== null
                    ? __("Proxmox can't read this storage on :node.", ['node' => $target->display_name])
                    : $this->capacity->rejects($target, $storage, (int) $bytes),
            );
        });
    }

    /**
     * The storage used when none was picked: the one of the same name, or the
     * only one that has room. Any other is for an admin to decide, since names
     * are how they say which storages are alike.
     *
     * @param  Collection<int, MigrationStorageData>  $options
     */
    public function default(Server $server, Node $target, Collection $options): ?MigrationStorageData
    {
        $usable = $options->filter(fn (MigrationStorageData $option) => $option->refusal === null);
        $sameName = $this->on($target)->firstWhere('name', $server->storage->name);

        return $usable->firstWhere('id', $sameName?->id)
            ?? ($usable->count() === 1 ? $usable->first() : null);
    }

    /** Why the disks that keep their storage's name don't fit there, or null when they do. */
    public function refusalForStaying(Server $server, Node $target, MigrationTransport $transport, MigrationPreconditionData $preconditions): ?string
    {
        $staying = $this->staying($server, $transport, $this->toPlace($server, $target, $transport, $preconditions));

        return $this->on($target)
            ->map(fn (Storage $storage) => $this->capacity->rejects($target, $storage, (int) $staying->get($storage->name, 0)))
            ->first(fn (?string $refusal) => $refusal !== null);
    }

    /**
     * Where each storage's disks go, by its name on the source. Only those that
     * go to one of another name.
     *
     * @return array<string, string>
     */
    public function mapping(Server $server, Node $target, MigrationTransport $transport, MigrationPreconditionData $preconditions, ?Storage $picked): array
    {
        if ($picked === null) {
            return [];
        }

        return $this->toPlace($server, $target, $transport, $preconditions)
            ->reject(fn (int $bytes, string $name) => $name === $picked->name)
            ->map(fn () => $picked->name)
            ->all();
    }

    /**
     * Bytes the picked storage has to take, by the name of the storage they
     * are on now. Empty when no storage has to be picked.
     *
     * @return Collection<string, int>
     */
    public function toPlace(Server $server, Node $target, MigrationTransport $transport, MigrationPreconditionData $preconditions): Collection
    {
        $sizes = $this->moving($server, $transport);

        if ($transport === MigrationTransport::Anchor) {
            return $sizes;
        }

        // Volumes Convoy keeps no record of, such as the cloud-init drive.
        foreach ($preconditions->localDisks as $disk) {
            if ($disk instanceof LocalDiskData && ! $disk->isIso() && ! $sizes->has($disk->storage())) {
                $sizes->put($disk->storage(), 0);
            }
        }

        $there = $target->loadMissing('storages')->storages->pluck('name')
            ->diff($preconditions->blockerFor($target->name)->unavailableStorages ?? []);

        return $sizes->filter(fn (int $bytes, string $name) => $name === $server->storage->name || ! $there->contains($name));
    }

    /** @return Collection<int, Storage> */
    private function on(Node $target): Collection
    {
        return $target->loadMissing('storages')->storages->toBase()
            ->filter(fn (Storage $storage) => $storage->stores_kvm)
            ->sortBy('name')
            ->values();
    }

    /**
     * Bytes that keep the name of their storage.
     *
     * @param  Collection<string, int>  $toPlace
     * @return Collection<string, int>
     */
    private function staying(Server $server, MigrationTransport $transport, Collection $toPlace): Collection
    {
        return $this->moving($server, $transport)->diffKeys($toPlace);
    }

    /**
     * The disks a move copies, as bytes by the name of the storage they are on.
     *
     * @return Collection<string, int>
     */
    private function moving(Server $server, MigrationTransport $transport): Collection
    {
        $disks = $server->loadMissing('disks.storage')->disks->toBase();

        if ($disks->isEmpty()) {
            return collect([$server->storage->name => (int) $server->disk])
                ->reject(fn () => $transport === MigrationTransport::Cluster && $server->storage->is_pve_shared);
        }

        return $disks
            ->reject(fn (ServerDisk $disk) => $transport === MigrationTransport::Cluster && $disk->storage->is_pve_shared)
            ->groupBy(fn (ServerDisk $disk) => $disk->storage->name)
            ->map(fn (Collection $disks) => (int) $disks->sum('size'));
    }
}
