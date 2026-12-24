<?php

namespace App\Services\Servers;

use App\Data\Server\MountedMediaData;
use App\Data\Server\Proxmox\Config\DiskData;
use App\Enums\Server\Disk\DiskMediaType;
use App\Enums\Server\MediaMountState;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\ISOAlreadyMountedException;
use App\Exceptions\Service\Server\Allocation\ISOAlreadyUnmountedException;
use App\Exceptions\Service\Server\Allocation\NoAvailableDiskInterfaceException;
use App\Jobs\Server\MountCopiedISOJob;
use App\Models\ISO;
use App\Models\Server;
use App\Services\ISOs\ISOResidencyService;
use App\Services\ISOs\PendingMounts;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

/**
 * The ISOs in a server's CD drives.
 *
 * A running server can't get or lose a drive, only what is in one. So an ISO is
 * ejected by emptying its drive, which stays, and the next one goes in there.
 */
class ServerMediaService
{
    private const IDE_SLOTS = ['ide0', 'ide1', 'ide2', 'ide3'];

    public function __construct(
        private ProxmoxConfigClient $config,
        private MediaEjectService $ejector,
        private ISOResidencyService $residency,
        private PendingMounts $pending,
        private ProxmoxTaskWatcher $tasks,
    ) {}

    /**
     * @return Collection<int, MountedMediaData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function mounted(Server $server): Collection
    {
        $mounted = $this->drives($server)
            ->map(function (array $drive, string $slot) {
                $disk = $this->medium($drive['now']) ?? $this->medium($drive['next']);

                return $disk === null ? null : new MountedMediaData(
                    drive: $slot,
                    name: $this->fileName($disk->volume),
                    size: $disk->size,
                    state: $this->medium($drive['now']) === null ? MediaMountState::AT_RESTART : MediaMountState::MOUNTED,
                    volume: $disk->volume,
                );
            })
            ->filter()
            ->values();

        $names = ISO::query()->whereIn('file_name', $mounted->pluck('name'))->pluck('name', 'file_name');

        return $mounted->each(fn (MountedMediaData $media) => $media->name = $names[$media->name] ?? $media->name);
    }

    /**
     * Mounts the ISO, once the node has it.
     *
     * @throws ConnectionException
     * @throws ISOAlreadyMountedException
     * @throws NoAvailableDiskInterfaceException
     * @throws RequestException
     */
    public function mount(Server $server, ISO $iso): MediaMountState
    {
        if ($this->pending->isWaiting($server, $iso)) {
            return MediaMountState::COPYING;
        }

        $upid = $this->copyToNode($server, $iso);

        if ($upid === null) {
            $this->pending->forget($server, $iso);

            return $this->insert($server, $iso);
        }

        $this->pending->wait($server, $iso);

        MountCopiedISOJob::dispatch($server, $iso, $server->node_id, $upid)
            ->delay(now()->addSeconds(MountCopiedISOJob::POLL_SECONDS));

        return MediaMountState::COPYING;
    }

    /**
     * Puts an ISO the node has in a drive.
     *
     * @throws ConnectionException
     * @throws ISOAlreadyMountedException
     * @throws NoAvailableDiskInterfaceException
     * @throws RequestException
     */
    public function insert(Server $server, ISO $iso): MediaMountState
    {
        $volume = $this->residency->volume($server->node, $iso);

        // Its digest makes Proxmox refuse the write if somebody else took the drive since.
        $config = $this->config->setServer($server)->getConfig();
        $drives = $this->drives($server);

        if ($this->holding($drives, $volume)->isNotEmpty()) {
            throw new ISOAlreadyMountedException;
        }

        $isEmpty = fn (array $drive) => $drive['now']?->diskMediaType === DiskMediaType::CDROM
            && $drive['now']->volume === 'none'
            && $drive['next'] === null;

        $slot = $drives->filter($isEmpty)->keys()->first()
            ?? collect(self::IDE_SLOTS)
                ->diff($config->disks->map(fn (DiskData $disk) => $disk->interface->value))
                ->diff($drives->keys())
                ->first()
            ?? throw new NoAvailableDiskInterfaceException;

        $this->config->update([$slot => "$volume,media=cdrom"], $config->digest);

        return $this->medium($this->drives($server)[$slot]['next'] ?? null) === null
            ? MediaMountState::MOUNTED
            : MediaMountState::AT_RESTART;
    }

    /**
     * Takes the ISO out of the server, or gives up on one the node is still downloading.
     *
     * @throws ConnectionException
     * @throws ISOAlreadyUnmountedException
     * @throws RequestException
     */
    public function unmount(Server $server, ISO $iso): void
    {
        if ($this->pending->find($server, $iso) !== null) {
            $this->pending->forget($server, $iso);

            return;
        }

        $slots = $this->holding($this->drives($server), $this->residency->volume($server->node, $iso))->keys();

        if ($slots->isEmpty()) {
            throw new ISOAlreadyUnmountedException;
        }

        $slots->each(fn (string $slot) => $this->eject($server, $slot));
    }

    /**
     * @return string the ISO that was in the drive
     *
     * @throws ConnectionException
     * @throws ISOAlreadyUnmountedException
     * @throws RequestException
     */
    public function eject(Server $server, string $slot): string
    {
        $media = $this->mounted($server)->firstWhere('drive', $slot) ?? throw new ISOAlreadyUnmountedException;

        if ($media->state === MediaMountState::AT_RESTART) {
            // The server doesn't have the drive yet, so it can be taken back altogether.
            $this->config->setServer($server)->update(['delete' => $slot]);
        } else {
            $this->ejector->eject($server, [$media->volume]);
        }

        return $media->name;
    }

    /**
     * Has the node download the ISO, unless it has it.
     *
     * @return ?string the task to wait for
     */
    private function copyToNode(Server $server, ISO $iso): ?string
    {
        if ($this->residency->isResident($server->node, $iso)) {
            return null;
        }

        $running = $this->pending->copyTask($server->node, $iso);

        if ($running !== null && $this->tasks->finished($server->node, $running) === null) {
            return $running;
        }

        $upid = $this->residency->ensureResident($server->node, $iso);

        if ($upid !== null) {
            $this->pending->rememberCopy($server->node, $iso, $upid);
        }

        return $upid;
    }

    /**
     * What is in each slot now, and what is once the server is restarted from the panel. `next` is
     * null when that is the same.
     *
     * @return Collection<string, array{now: ?DiskData, next: ?DiskData}>
     */
    private function drives(Server $server): Collection
    {
        $parse = fn (string $slot, mixed $value) => is_string($value) ? DiskData::fromRaw($slot, $value) : null;

        return collect($this->config->setServer($server)->getPendingConfig())
            ->filter(fn (array $row) => preg_match('/^(ide|sata|scsi)\d+$/', (string) ($row['key'] ?? '')) === 1)
            ->mapWithKeys(fn (array $row) => [$row['key'] => [
                'now' => $parse($row['key'], $row['value'] ?? null),
                'next' => $parse($row['key'], $row['pending'] ?? null),
            ]]);
    }

    /**
     * @param  Collection<string, array{now: ?DiskData, next: ?DiskData}>  $drives
     * @return Collection<string, array{now: ?DiskData, next: ?DiskData}>
     */
    private function holding(Collection $drives, string $volume): Collection
    {
        return $drives->filter(fn (array $drive) => $volume === ($this->medium($drive['now']) ?? $this->medium($drive['next']))?->volume);
    }

    /** The drive if it's a CD drive with an ISO in it. The cloud-init drive isn't one. */
    private function medium(?DiskData $disk): ?DiskData
    {
        return $disk !== null
            && $disk->diskMediaType === DiskMediaType::CDROM
            && $disk->volume !== 'none'
            && preg_match('/-cloudinit(\.\w+)?$/', $disk->volume) !== 1
                ? $disk
                : null;
    }

    /** `local:iso/debian-13.iso` is `debian-13.iso`. */
    private function fileName(string $volume): string
    {
        return basename($volume);
    }
}
