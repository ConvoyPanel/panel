<?php

namespace App\Services\Proxmox\Server;

use App\Data\Server\Proxmox\Backup\BackupData;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Storage;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxBackupClient extends ProxmoxClient
{
    private const ALLOW_IDENTITY_MISMATCH = 'allow-identity-mismatch';

    /**
     * The archives on a storage, of one guest or of all of them.
     *
     * Guests of other nodes are in it too when they share the storage and the VMID, which nodes
     * outside a cluster can. An archive is only the server's when its name says so.
     *
     * @return Collection<int, BackupData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getBackups(Storage $storage, ?int $vmid = null): Collection
    {
        $response = $this->getHttpClientWithParams([
            'storage' => $storage->name,
        ])
            ->get('/api2/json/nodes/{node}/storage/{storage}/content', array_filter([
                'content' => 'backup',
                'vmid' => $vmid,
            ]))
            ->json();

        return collect($this->getData($response))->map(fn (array $backup): BackupData => BackupData::fromRaw($backup))->values();
    }

    /**
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function backup(BackupMode $mode, BackupCompressionType $compressionType, string $storage): string
    {
        $parsedMode = match ($mode) {
            BackupMode::KILL => 'stop',
            default => $mode->value,
        };

        $response = $this->getHttpClientWithParams()
            ->post('/api2/json/nodes/{node}/vzdump', [
                'vmid' => $this->getServer()->vmid,
                'storage' => $storage,
                'mode' => $parsedMode,
                'compress' => $compressionType === BackupCompressionType::NONE ? (int) false : $compressionType->value,
            ])
            ->json();

        return $this->getData($response);
    }

    /**
     * The guest config inside a backup, as Proxmox stored it. Read from the start of the
     * archive, so it doesn't unpack the disks.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getArchivedConfig(string $volumeId): string
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/vzdump/extractconfig', [
                'volume' => $volumeId,
            ])
            ->json();

        return (string) $this->getData($response);
    }

    /**
     * Restores over the guest, or makes a new one. Without a guest to replace Proxmox is left to
     * refuse a VMID that something else has by now.
     *
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function restore(string $volumeId, bool $isReplacing = true): string
    {
        if (! $isReplacing) {
            $response = $this->unchecked(UncheckedGuest::NEW)->getHttpClientWithParams()->post('/api2/json/nodes/{node}/qemu', [
                'vmid' => $this->getServer()->vmid,
                'archive' => $volumeId,
            ]);

            return $this->getData($response->json());
        }

        $params = [
            'vmid' => $this->getServer()->vmid,
            'force' => true,
            'archive' => $volumeId,
            // A rebuild deletes the guest and creates it again, and Proxmox VE
            // 9.3 gives the new one a new uid. Without this it refuses every
            // backup taken before the rebuild as another guest's.
            self::ALLOW_IDENTITY_MISMATCH => true,
        ];

        try {
            return $this->getData($this->getHttpClientWithParams()->post('/api2/json/nodes/{node}/qemu', $params)->json());
        } catch (RequestException $e) {
            // A release from before the check doesn't know the parameter, and
            // has no identity to check either.
            if (! array_key_exists(self::ALLOW_IDENTITY_MISMATCH, (array) $e->response->json('errors'))) {
                throw $e;
            }

            unset($params[self::ALLOW_IDENTITY_MISMATCH]);

            return $this->getData($this->getHttpClientWithParams()->post('/api2/json/nodes/{node}/qemu', $params)->json());
        }
    }

    /**
     * Asks for an archive to be deleted. Proxmox does it in a task, so an archive it refuses to
     * delete, such as a protected one, only shows in how that task ends.
     *
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function delete(BackupData $archive): string
    {
        $response = $this->getHttpClientWithParams([
            'storage' => $archive->storage(),
            'backup' => $archive->volumeId,
        ])
            ->delete('/api2/json/nodes/{node}/storage/{storage}/content/{backup}')
            ->json();

        return $this->getData($response);
    }

    /**
     * Protects an archive, or takes that back. Proxmox and a backup server delete no protected
     * one, whether by hand or by a retention rule.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function setProtected(BackupData $archive, bool $isProtected): void
    {
        $this->getHttpClientWithParams([
            'storage' => $archive->storage(),
            'backup' => $archive->volumeId,
        ])->put('/api2/json/nodes/{node}/storage/{storage}/content/{backup}', ['protected' => (int) $isProtected]);
    }
}
