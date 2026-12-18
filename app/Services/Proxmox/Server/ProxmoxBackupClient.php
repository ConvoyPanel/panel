<?php

namespace App\Services\Proxmox\Server;

use App\Data\Server\Proxmox\Backup\BackupData;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Backup;
use App\Models\Storage;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxBackupClient extends ProxmoxClient
{
    private const ALLOW_IDENTITY_MISMATCH = 'allow-identity-mismatch';

    /**
     * @return Collection<int, BackupData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getBackups(Storage $storage): Collection
    {
        $response = $this->getHttpClientWithParams([
            'storage' => $storage->name,
        ])
            ->get('/api2/json/nodes/{node}/storage/{storage}/content', [
                'content' => 'backup',
                'vmid' => $this->getServer()->vmid,
            ])
            ->json();

        return BackupData::collect(
            array_map(fn (array $backup) => BackupData::fromRaw($backup), $this->getData($response)),
            Collection::class
        );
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
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function restore(Backup $backup): string
    {
        $params = [
            'vmid' => $this->getServer()->vmid,
            'force' => true,
            'archive' => "{$backup->storage->name}:backup/{$backup->file_name}",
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
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function delete(Backup $backup): string
    {
        $response = $this->getHttpClientWithParams([
            'storage' => $backup->storage->name,
            'backup' => "{$backup->storage->name}:backup/{$backup->file_name}",
        ])
            ->delete('/api2/json/nodes/{node}/storage/{storage}/content/{backup}')
            ->json();

        return $this->getData($response);
    }
}
