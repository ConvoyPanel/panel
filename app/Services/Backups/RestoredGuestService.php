<?php

namespace App\Services\Backups;

use App\Data\Server\Proxmox\Config\DiskData;
use App\Enums\Server\DiskInterface;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\NoAvailableDiskInterfaceException;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Nodes\ServerRateLimitsSyncService;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Servers\DiskResizeService;
use App\Services\Servers\FirewallSnapshotService;
use App\Services\Servers\ServerNetworkService;
use App\Services\Servers\ServerTagService;
use App\Services\Servers\VmSyncService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\RestorePlan;
use App\Support\MacAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Makes a restored guest the panel's server again. Proxmox brings back the backup's whole
 * config; only its disks are wanted. The plan, network and firewall are the panel's, and disks
 * added since the backup go back on.
 *
 * Every step can run again after a failure, because the job that calls this is retried.
 */
class RestoredGuestService
{
    /** How long to wait for a config change to show, once Proxmox says it made it. */
    private const CONFIG_POLL_ATTEMPTS = 10;

    private const CONFIG_POLL_INTERVAL_MS = 500;

    public function __construct(
        private ProxmoxConfigClient $configClient,
        private DiskResizeService $diskResize,
        private FirewallSnapshotService $firewall,
        private VmSyncService $vmSync,
        private ServerNetworkService $network,
        private ServerRateLimitsSyncService $rateLimits,
        private ServerTagService $tags,
    ) {}

    /**
     * Empties the slots the backup is about to take, so Proxmox leaves the disks in them alone.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function detach(Server $server, RestorePlan $plan): void
    {
        $slots = $plan->slotsToDetach();

        if ($slots === []) {
            return;
        }

        $config = $this->config($server);
        $this->configClient->updateVolumes(['delete' => implode(',', $slots)], $config['digest'] ?? null);

        $volumes = array_column(array_filter($plan->kept, fn (array $disk) => $disk['detach']), 'volume');

        $this->waitFor(
            $server,
            fn (array $config): bool => array_intersect($volumes, array_column(BackupContents::disksOf($config), 'volume')) === []
                && array_diff($volumes, BackupContents::unusedOf($config)) === [],
            "Proxmox didn't detach the disks that are newer than the backup.",
        );
    }

    /**
     * Puts the disks added after the backup back on: in their old slots, or in the next free
     * one where the backup's disk has taken it.
     *
     * @return array<string, string> the slot each volume is in
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function reattach(Server $server, RestorePlan $plan): array
    {
        if ($plan->kept === []) {
            return [];
        }

        $config = $this->config($server);
        $taken = array_keys(array_filter(
            $config,
            fn (string $key): bool => preg_match(BackupContents::DISK_SLOT, $key) === 1,
            ARRAY_FILTER_USE_KEY,
        ));
        $attached = array_flip(array_column(BackupContents::disksOf($config), 'volume'));
        $slots = array_keys(BackupContents::disksOf($config));

        $placed = [];
        $payload = [];

        foreach ($plan->kept as $disk) {
            if (isset($attached[$disk['volume']])) {
                $placed[$disk['volume']] = $slots[$attached[$disk['volume']]];

                continue;
            }

            $slot = in_array($disk['slot'], $taken, true) ? $this->freeSlot($disk['slot'], $taken) : $disk['slot'];

            $taken[] = $slot;
            $placed[$disk['volume']] = $slot;
            $payload[$slot] = $disk['config'];
        }

        if ($payload !== []) {
            $this->configClient->setServer($server)->updateVolumes($payload, $config['digest'] ?? null);

            $volumes = array_column($plan->kept, 'volume');

            $this->waitFor(
                $server,
                fn (array $config): bool => array_diff($volumes, array_column(BackupContents::disksOf($config), 'volume')) === [],
                "Proxmox didn't attach the disks that were added after the backup.",
            );
        }

        return $placed;
    }

    /**
     * After a restore that failed: the disks taken off for it go back on, and the firewall is
     * the server's own again.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function revert(Server $server, RestorePlan $plan): void
    {
        $placed = $this->reattach($server, $plan);

        foreach ($plan->kept as $disk) {
            if ($disk['disk_id'] !== null && $placed[$disk['volume']] !== $disk['slot']) {
                $server->disks()->whereKey($disk['disk_id'])->update(['interface' => $placed[$disk['volume']]]);
            }
        }

        if ($plan->firewall !== null) {
            $this->firewall->restore($server, $plan->firewall);
        }
    }

    /**
     * Everything that follows a restore Proxmox finished.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function finish(Server $server, RestorePlan $plan): void
    {
        $placed = $this->reattach($server, $plan);

        $this->syncDisks($server, $plan, $placed);
        $this->growDisks($server, $plan);

        // Before the sync, which adds the address filters and the firewall policies to it.
        if ($plan->firewall !== null) {
            $this->firewall->restore($server, $plan->firewall);
        }

        if (! empty($server->hardware_overrides)) {
            $this->configClient->setServer($server)->update($server->hardware_overrides);
        }

        $this->tags->reclaimTags($server);
        $this->vmSync->handle($server);
        $this->rateLimits->sync($server);

        $this->verify($server, $plan);
        $this->deleteReplacedDisk($server, $plan);
    }

    /**
     * Rewrites the panel's disk list from what the guest has now.
     *
     * @param  array<string, string>  $placed
     */
    private function syncDisks(Server $server, RestorePlan $plan, array $placed): void
    {
        $disks = BackupContents::disksOf($this->config($server));
        $storages = $server->node->storages()->get()->keyBy('name');

        $wanted = [
            ...$plan->restored,
            ...array_map(fn (array $disk): array => [...$disk, 'slot' => $placed[$disk['volume']], 'primary' => false], $plan->kept),
        ];

        DB::transaction(function () use ($server, $disks, $storages, $wanted, $plan) {
            $rows = $server->disks()->lockForUpdate()->get()->keyBy('id');

            // A server has one disk to a slot, so the slots are cleared before they are dealt
            // out again.
            $bySlot = $rows->whereNotNull('interface')->keyBy('interface');
            // A disk without one hasn't been created on the guest yet, and the next sync does.
            $pending = $rows->whereNull('interface')->where('is_primary', false)->modelKeys();
            $rows->each->update(['interface' => null]);

            $listed = [];

            foreach ($wanted as $disk) {
                $onGuest = $disks[$disk['slot']] ?? throw new RuntimeException("The restored server has no disk in {$disk['slot']}.");
                $storage = $storages->get($onGuest['storage']);

                // Only a disk someone attached in Proxmox can be on a storage the panel
                // doesn't have, and it wasn't listed before either.
                if (! $storage instanceof Storage) {
                    continue;
                }

                $row = $rows->get($disk['disk_id'])
                    ?? ($disk['primary'] ? $rows->firstWhere('is_primary', true) : null)
                    // A run of this that failed later has already listed it.
                    ?? $this->unclaimed($bySlot->get($disk['slot']), $plan)
                    ?? $server->disks()->make([
                        'disk_index' => (int) $rows->max('disk_index') + count($listed) + 1,
                        // Before the backup it came from, so restoring that backup again
                        // takes it for the same disk.
                        'created_at' => $plan->takenAt->subSecond(),
                    ]);

                $row->fill([
                    'interface' => $disk['slot'],
                    'storage_id' => $storage->id,
                    'size' => max($onGuest['size'], $disk['size']),
                    'is_primary' => $disk['primary'],
                    'moving_to_storage_id' => null,
                ])->save();

                $listed[] = $row->id;

                if ($disk['primary']) {
                    $server->update(['storage_id' => $storage->id, 'disk' => $row->size]);
                }
            }

            $server->disks()->whereKeyNot([...$listed, ...$pending])->delete();
        });

        $server->unsetRelation('disks');
    }

    /** The row in a slot, unless the plan gives it to a disk that has since moved. */
    private function unclaimed(?ServerDisk $row, RestorePlan $plan): ?ServerDisk
    {
        $claimed = array_filter(array_column([...$plan->kept, ...$plan->restored], 'disk_id'));

        return $row !== null && in_array($row->id, $claimed, true) ? null : $row;
    }

    /**
     * A disk that has grown since the backup comes back at its old size.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function growDisks(Server $server, RestorePlan $plan): void
    {
        $disks = $this->configClient->setServer($server)->getConfig()->disks;

        foreach ($plan->restored as $disk) {
            $onGuest = $disks->first(fn (DiskData $data): bool => $data->interface->value === $disk['slot']);

            if ($onGuest !== null && $onGuest->size < $disk['size']) {
                $this->diskResize->resize($server, $onGuest, $disk['size']);
            }
        }
    }

    /**
     * Reads the guest back. A server left with the backup's network could take an address
     * another one has now, so this doesn't rely on the writes alone.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function verify(Server $server, RestorePlan $plan): void
    {
        $this->waitFor($server, function (array $config) use ($server, $plan) {
            $guest = $this->configClient->setServer($server)->getConfig();
            $device = $this->network->initialNetworkDevice($server);
            $volumes = array_column(BackupContents::disksOf($config), 'volume');
            $addresses = $this->network->getPrimaryAddresses($server);

            return array_diff(array_column($plan->kept, 'volume'), $volumes) === []
                && $guest->cpu->coreCount === $server->cpu
                && intdiv((int) $guest->memory, 1024 ** 2) === intdiv($server->memory, 1024 ** 2)
                && ($device === null || $guest->networkDevices->every(
                    fn ($onGuest): bool => $onGuest->bridge === $device->bridge
                        // Null also stands for a tag the panel leaves alone.
                        && ($device->vlanTag === null || $onGuest->vlanTag === $device->vlanTag)
                        && ($device->macAddress === null || MacAddress::same($device->macAddress, $onGuest->macAddress)),
                ))
                && $guest->networkDevices->every(fn ($onGuest): bool => $this->hasAddress($config["ipconfig{$onGuest->id}"] ?? '', 'ip', $addresses->ipv4?->ip)
                    && $this->hasAddress($config["ipconfig{$onGuest->id}"] ?? '', 'ip6', $addresses->ipv6?->ip));
        }, "Proxmox didn't keep the server's plan and network settings.");
    }

    /** Whether a cloud-init network setting has this address, or none when there is none. */
    private function hasAddress(string $ipconfig, string $key, ?string $address): bool
    {
        $configured = preg_match("/(?:^|,){$key}=([^,\/]+)/", $ipconfig, $matches) === 1 ? $matches[1] : null;

        return $configured === $address;
    }

    /**
     * Deletes the system disk the backup's replaced from another slot, as Proxmox does with one
     * in the same slot. Attached, it would offer the guest a second system to boot.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function deleteReplacedDisk(Server $server, RestorePlan $plan): void
    {
        if ($plan->replaced === null) {
            return;
        }

        $config = $this->config($server);
        $key = array_search($plan->replaced['volume'], BackupContents::unusedOf($config), true);

        if ($key !== false) {
            $this->configClient->updateVolumes(['delete' => $key], $config['digest'] ?? null);
        }
    }

    /** @param  list<string>  $taken */
    private function freeSlot(string $slot, array $taken): string
    {
        foreach (array_unique([rtrim($slot, '0123456789'), 'scsi']) as $bus) {
            $used = array_map(
                fn (string $key): int => (int) substr($key, strlen($bus)),
                array_filter($taken, fn (string $key): bool => preg_match("/^{$bus}\d+$/", $key) === 1),
            );

            $free = DiskInterface::getNextAvailableSlot($bus, $used);

            if ($free !== null) {
                return $bus.$free;
            }
        }

        throw new NoAvailableDiskInterfaceException;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function config(Server $server): array
    {
        return $this->configClient->setServer($server)->getRawConfig();
    }

    /**
     * @param  callable(array<string, mixed>): bool  $done
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function waitFor(Server $server, callable $done, string $failure): void
    {
        for ($attempt = 0; $attempt < self::CONFIG_POLL_ATTEMPTS; $attempt++) {
            if ($attempt > 0) {
                Sleep::for(self::CONFIG_POLL_INTERVAL_MS)->milliseconds();
            }

            if ($done($this->config($server))) {
                return;
            }
        }

        throw new RuntimeException($failure);
    }
}
