<?php

namespace App\Services\Servers;

use App\Data\Server\MountedMediaData;
use App\Data\Server\Proxmox\Config\DiskData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\Disk\DiskMediaType;
use App\Enums\Server\MediaMountState;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\ISOAlreadyMountedException;
use App\Exceptions\Service\Server\Allocation\ISOAlreadyUnmountedException;
use App\Exceptions\Service\Server\Allocation\NoAvailableDiskInterfaceException;
use App\Facades\Audit;
use App\Jobs\Server\MountCopiedISOJob;
use App\Models\ISO;
use App\Models\Server;
use App\Models\SystemActor;
use App\Services\ISOs\ISOResidencyService;
use App\Services\ISOs\PendingMounts;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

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
        private ProxmoxServerClient $client,
        private SendServerPowerCommand $power,
        private ServerPowerLockService $powerLock,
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

        $names = ISO::namesOf($mounted->pluck('name'));

        return $mounted->each(fn (MountedMediaData $media) => $media->name = $names[$media->name] ?? $media->name);
    }

    /**
     * Mounts the ISO, once the node has it, and restarts the server from it if asked to.
     *
     * @throws ConnectionException
     * @throws ISOAlreadyMountedException
     * @throws NoAvailableDiskInterfaceException
     * @throws PowerActionInProgressException
     * @throws RequestException
     */
    public function mount(Server $server, ISO $iso, bool $restarts = false): MediaMountState
    {
        if ($restarts && $this->powerLock->pending($server) !== null) {
            throw new PowerActionInProgressException;
        }

        if ($this->pending->isWaiting($server, $iso)) {
            $this->pending->wait($server, $iso, $restarts);

            return MediaMountState::COPYING;
        }

        $upid = $this->copyToNode($server, $iso);

        if ($upid === null) {
            $this->pending->forget($server, $iso);

            return $restarts ? $this->restartFrom($server, $iso) : $this->insert($server, $iso);
        }

        $this->pending->wait($server, $iso, $restarts);

        MountCopiedISOJob::dispatch($server, $iso, $server->node_id, $upid)
            ->delay(now()->addSeconds(MountCopiedISOJob::POLL_SECONDS));

        return MediaMountState::COPYING;
    }

    /**
     * Restarts the server from an ISO the node has, or starts it if it's off. It starts from the
     * ISO every time until that is ejected.
     *
     * @throws ConnectionException
     * @throws NoAvailableDiskInterfaceException
     * @throws PowerActionInProgressException
     * @throws RefusedException if it's paused
     * @throws RequestException
     */
    public function restartFrom(Server $server, ISO $iso): MediaMountState
    {
        // Before anything is changed for a restart that is refused.
        $this->power->assertNotPaused($server);

        try {
            $this->insert($server, $iso);
        } catch (ISOAlreadyMountedException) {
            // Then it only has to start from it.
        }

        $slot = $this->holding($this->drives($server), $this->residency->volume($server->node, $iso))->keys()->first();
        $config = $this->config->setServer($server)->getRawConfig();
        $others = $this->bootOrder($config) ?: $this->disks($config);

        $this->setBootOrder($server, [$slot, ...array_diff($others, [$slot])]);

        $isOff = $this->client->setServer($server)->getState()->powerState === PowerState::STOPPED;
        $command = $isOff ? PowerCommand::START : PowerCommand::RESTART;

        $this->power->handle($server, $command);
        $this->powerLock->attachEntry($server, Audit::record(
            AuditEvent::SERVER_POWER_SENT,
            subject: $server,
            properties: ['command' => $command->value],
            // In the queue, once the node had downloaded the ISO.
            actor: Auth::check() ? null : SystemActor::instance(),
        ));

        // A restart gives a running server the drives it didn't have.
        return MediaMountState::MOUNTED;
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

        $isEmpty = fn (array $drive): bool => $drive['now']?->diskMediaType === DiskMediaType::CDROM
            && $drive['now']->volume === 'none'
            && $drive['next'] === null;

        $slot = $drives->filter($isEmpty)->keys()->first()
            ?? collect(self::IDE_SLOTS)
                ->diff($config->disks->map(fn (DiskData $disk): string => $disk->interface->value))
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

        $slots->each(fn (string $slot): string => $this->eject($server, $slot));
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

        $this->startFromOthers($server, $slot, isDriveKept: $media->state !== MediaMountState::AT_RESTART);

        if ($media->state === MediaMountState::AT_RESTART) {
            // The server doesn't have the drive yet, so it can be taken back altogether.
            $this->config->setServer($server)->update(['delete' => $slot]);
        } else {
            $this->ejector->eject($server, [$media->volume]);
        }

        return $media->name;
    }

    /**
     * The server started from the drive while the ISO was in it. Empty, it goes last, where Proxmox
     * puts a new one. A drive that goes away can't stay in the order at all.
     */
    private function startFromOthers(Server $server, string $slot, bool $isDriveKept): void
    {
        $order = $this->bootOrder($this->config->setServer($server)->getRawConfig());
        $others = array_values(array_diff($order, [$slot]));

        if ($others === [] || ($isDriveKept ? $order[0] !== $slot : ! in_array($slot, $order, true))) {
            return;
        }

        $this->setBootOrder($server, $isDriveKept ? [...$others, $slot] : $others);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<string> network cards included, which a server can start from too
     */
    private function bootOrder(array $config): array
    {
        return preg_match('/order=([^,]+)/', (string) ($config['boot'] ?? ''), $matches) === 1 ? explode(';', $matches[1]) : [];
    }

    /**
     * What Proxmox starts from without an order.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    private function disks(array $config): array
    {
        return array_values(array_filter(
            array_keys($config),
            fn (string $key): bool => preg_match('/^(ide|sata|scsi|virtio)\d+$/', $key) === 1
                && ! str_contains((string) $config[$key], 'media=cdrom'),
        ));
    }

    /** @param  list<string>  $slots */
    private function setBootOrder(Server $server, array $slots): void
    {
        $this->config->setServer($server)->update(['boot' => 'order='.implode(';', $slots)]);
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
        $parse = fn (string $slot, mixed $value): ?DiskData => is_string($value) ? DiskData::fromRaw($slot, $value) : null;

        return collect($this->config->setServer($server)->getPendingConfig())
            ->filter(fn (array $row): bool => preg_match('/^(ide|sata|scsi)\d+$/', (string) ($row['key'] ?? '')) === 1)
            ->mapWithKeys(fn (array $row): array => [$row['key'] => [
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
        return $drives->filter(fn (array $drive): bool => $volume === ($this->medium($drive['now']) ?? $this->medium($drive['next']))?->volume);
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
