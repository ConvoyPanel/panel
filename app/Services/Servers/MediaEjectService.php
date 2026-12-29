<?php

namespace App\Services\Servers;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;

/**
 * Takes ISOs out of a server's drives, also while it runs.
 *
 * Removing the drive itself waits for the next start on a running guest, and
 * until then the guest still boots the ISO and Proxmox still refuses to move
 * it. Emptying the drive works at once, so the empty drive stays.
 */
class MediaEjectService
{
    public function __construct(private ProxmoxConfigClient $config) {}

    /**
     * The drives with an ISO in them right now, whatever is waiting for the
     * next start. The cloud-init drive isn't one of them.
     *
     * @return array<string, string> volumes, keyed by drive
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function mounted(Server $server): array
    {
        $mounted = [];

        foreach ($this->config->setServer($server)->getPendingConfig() as $row) {
            $value = $row['value'] ?? null;

            if (! is_string($value)
                || preg_match('/^(ide|sata|scsi)\d+$/', (string) ($row['key'] ?? '')) !== 1
                || ! str_contains($value, 'media=cdrom')) {
                continue;
            }

            $volume = Str::before($value, ',');

            if ($volume !== 'none' && ! str_contains($volume, 'cloudinit')) {
                $mounted[(string) $row['key']] = $volume;
            }
        }

        return $mounted;
    }

    /**
     * Empties the drives. An ISO that was removed while the guest ran, and is
     * still in the drive until the next start, goes too.
     *
     * @param  list<string>|null  $volumes  only these; null for every ISO
     * @return list<string> the volumes taken out
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function eject(Server $server, ?array $volumes = null): array
    {
        $mounted = array_filter(
            $this->mounted($server),
            fn (string $volume): bool => $volumes === null || in_array($volume, $volumes, true),
        );

        if ($mounted !== []) {
            $this->config->setServer($server)->update(array_fill_keys(array_keys($mounted), 'none,media=cdrom'));
        }

        return array_values($mounted);
    }
}
