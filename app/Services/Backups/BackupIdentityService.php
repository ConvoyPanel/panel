<?php

namespace App\Services\Backups;

use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupNotRecognizedException;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Services\Servers\GuestIdentityService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\BackupLocation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;

/**
 * Whose VM a backup is of.
 *
 * Proxmox backs up whatever has the server's VMID, and a restore puts its disks on the server, where
 * the owner can read them. So the SMBIOS UUID in the config inside the archive has to be the
 * server's, or one that its VM had before. A server's VM gets another UUID when:
 *
 * - an administrator confirms that a VM with another one is the server's. The server keeps the one
 *   it had, so its older backups are still recognized.
 * - it was rebuilt before Convoy kept UUIDs, as Proxmox gives every new VM its own. Convoy has no
 *   record of that one. Neither the name nor the addresses in the archive prove anything, because
 *   the owner chooses the name and Convoy itself used to write both to whatever VM was there. An
 *   administrator has to confirm it, once for all backups with that UUID.
 */
class BackupIdentityService
{
    public function __construct(private ProxmoxBackupClient $client) {}

    /**
     * Reads whose VM an archive is of and keeps it on the backup, for the list. One that can't be
     * read or doesn't say is tried again the next day.
     *
     * @return bool Whether it was read.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function record(Backup $backup, BackupLocation $location): bool
    {
        if ($backup->guest_uuid !== null || ! Cache::add("backup:{$backup->id}:identity-read", true, now()->addDay())) {
            return false;
        }

        $this->keep($backup, BackupContents::valuesOf(
            $this->client->setNode($location->node)->getArchivedConfig($location->archive->volumeId),
        ));

        return true;
    }

    /**
     * Before a restore.
     *
     * @param  array<string, string>  $config  from the archive
     * @param  bool  $canConfirm  whether it's an administrator who asks, who is told whose VM it may be
     * @param  bool  $isConfirmed  whether they say that it's the server's
     *
     * @throws BackupNotRecognizedException
     */
    public function assertOwn(Server $server, Backup $backup, array $config, bool $canConfirm, bool $isConfirmed): void
    {
        $uuid = $this->keep($backup, $config);

        if ($uuid !== null && $server->hasHadGuest($uuid)) {
            return;
        }

        if (! $canConfirm || ! $isConfirmed) {
            throw new BackupNotRecognizedException($server, $uuid, $canConfirm ? $config : null);
        }
    }

    /** @param  array<string, string>  $config */
    private function keep(Backup $backup, array $config): ?string
    {
        $uuid = GuestIdentityService::uuidIn($config);

        if ($uuid !== $backup->guest_uuid) {
            $backup->update(['guest_uuid' => $uuid]);
        }

        return $uuid;
    }
}
