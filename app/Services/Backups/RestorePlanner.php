<?php

namespace App\Services\Backups;

use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Models\Backup;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Services\Nodes\StorageCapacityService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\RestorePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Compares a server's disks with a backup's: which are replaced, which were added since and
 * stay, and which were deleted since and come back.
 */
class RestorePlanner
{
    public function __construct(private StorageCapacityService $capacity) {}

    /**
     * @param  array<string, mixed>  $config  the guest's current config, as Proxmox returns it, or
     *                                        nothing when the guest is gone
     * @param  ?RestorePlan  $unfinished  the plan of a restore before this one that wasn't
     *                                    finished, whose disks may still be off the guest
     */
    public function plan(
        Server $server,
        Backup $backup,
        BackupContents $contents,
        array $config,
        ?RestorePlan $unfinished = null,
    ): RestorePlan {
        $rows = $server->disks()->orderBy('disk_index')->get();
        $current = BackupContents::disksOf($config);
        $primary = $rows->firstWhere('is_primary', true);
        $primarySlot = $primary->interface ?? BackupContents::bootSlotOf($config, $current);

        $kept = [];
        $replaced = [];
        $replacedSystemDisk = null;

        foreach ($current as $slot => $disk) {
            // The system disk is the one a restore is for. The backup's takes its place,
            // whichever slot it is in.
            if ($slot === $primarySlot) {
                if (! isset($contents->disks[$slot])) {
                    $replacedSystemDisk = $disk;
                }

                continue;
            }

            $row = $rows->first(fn (ServerDisk $row): bool => ! $row->is_primary && $row->interface === $slot);
            $inBackup = $contents->disks[$slot] ?? null;

            if ($inBackup !== null
                && $slot !== $contents->bootSlot
                && ! $this->isNewer($server, $row, $disk['volume'], $backup, $inBackup['volume'])) {
                $replaced[$slot] = $row;

                continue;
            }

            $kept[] = [
                'slot' => $slot,
                'volume' => $disk['volume'],
                'config' => (string) $config[$slot],
                'disk_id' => $row?->id,
                'size' => max($disk['size'], (int) $row?->size),
                'storage' => $disk['storage'],
                'detach' => $inBackup !== null,
            ];
        }

        // The disks went with the guest. Those in the backup come back as the ones they were.
        if ($config === []) {
            $replaced = $rows
                ->filter(fn (ServerDisk $row): bool => ! $row->is_primary && isset($contents->disks[$row->interface]))
                ->reject(fn (ServerDisk $row): bool => $this->isNewer($server, $row, $contents->disks[$row->interface]['volume'], $backup, $contents->disks[$row->interface]['volume']))
                ->keyBy('interface')
                ->all();
        }

        $unused = BackupContents::unusedOf($config);

        foreach ($unfinished->kept ?? [] as $disk) {
            if (in_array($disk['volume'], $unused, true)) {
                $kept[] = [...$disk, 'detach' => false];
            }
        }

        if ($replacedSystemDisk === null && in_array($unfinished->replaced['volume'] ?? null, $unused, true)) {
            $replacedSystemDisk = $unfinished->replaced;
        }

        $restored = [];

        foreach ($contents->disks as $slot => $disk) {
            $isPrimary = $slot === $contents->bootSlot;
            $row = $isPrimary ? $primary : ($replaced[$slot] ?? null);

            $restored[] = [
                'slot' => $slot,
                'storage' => $disk['storage'],
                'disk_id' => $row?->id,
                // A disk that has grown since comes back at its old size and is grown again.
                // One that was larger in the backup stays that size: Proxmox can't shrink it.
                'size' => max($disk['size'], (int) ($isPrimary ? $server->disk : $row?->size)),
                'primary' => $isPrimary,
            ];
        }

        return new RestorePlan($kept, $restored, $replacedSystemDisk, CarbonImmutable::parse($backup->created_at));
    }

    /**
     * Refuses a restore whose disks wouldn't fit, or would land on a storage the panel doesn't
     * have for the node.
     *
     * @throws RefusedException
     */
    public function assertFits(Server $server, RestorePlan $plan): void
    {
        $node = $server->node;
        /** @var Collection<string, Storage> $storages */
        $storages = $node->storages()->get()->keyBy('name');

        $needed = [];

        // The replaced system disk is deleted last, so it needs its space until then.
        // A disk the panel doesn't list is there already and isn't in what the server holds.
        $kept = array_filter($plan->kept, fn (array $disk): bool => $disk['disk_id'] !== null);

        foreach ([...$plan->restored, ...$kept, ...array_filter([$plan->replaced])] as $disk) {
            $needed[$disk['storage']] = ($needed[$disk['storage']] ?? 0) + $disk['size'];
        }

        $held = $server->disks()->get()->groupBy('storage_id')->map(fn (Collection $disks): int => (int) $disks->sum('size'));

        foreach (array_unique(array_column($plan->restored, 'storage')) as $name) {
            $storage = $storages->get($name);

            if ($storage === null) {
                throw RefusedException::conflict(
                    'backup_storage_missing',
                    __("This backup has a disk on a storage that isn't available on the server's node any more, so it can't be restored. The server wasn't changed."),
                );
            }

            if ($this->capacity->rejects($node, $storage, $needed[$name] - ($held[$storage->id] ?? 0)) !== null) {
                throw RefusedException::conflict(
                    'insufficient_storage',
                    __("The server's disks wouldn't fit on its node's storage after this restore, so it wasn't started. The server wasn't changed."),
                );
            }
        }
    }

    /**
     * Whether the disk in a slot was added after the backup, so it isn't the one in the backup.
     *
     * A disk from before the panel kept the time it was added is taken for the backup's only
     * when nothing speaks against it, because the other mistake deletes it.
     */
    private function isNewer(Server $server, ?ServerDisk $row, string $volume, Backup $backup, string $backupVolume): bool
    {
        if ($row?->created_at !== null) {
            return $row->created_at->greaterThanOrEqualTo($backup->created_at);
        }

        return $volume !== $backupVolume
            || $server->auditLogs()
                ->where('event', AuditEvent::ADMIN_SERVER_DISK_CREATED)
                ->where('created_at', '>=', $backup->created_at)
                ->exists();
    }
}
