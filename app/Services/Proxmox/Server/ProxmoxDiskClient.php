<?php

namespace App\Services\Proxmox\Server;

use App\Data\Server\Proxmox\Config\DiskData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use App\Services\Servers\DiskResizeService;
use Illuminate\Http\Client\ConnectionException;

class ProxmoxDiskClient extends ProxmoxClient
{
    /**
     * Grow a disk to an absolute size.
     *
     * PVE forks a worker for this and answers with its UPID, so a successful
     * call means only that the resize was accepted -- see {@see DiskResizeService},
     * which is what callers should go through rather than this directly.
     *
     * @return mixed the task UPID, or null on a node that resized inline
     */
    /**
     * Copy a disk to another storage on the node, and remove the old volume once the copy
     * has finished. Works with the guest running.
     *
     * @return string Task UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function move(string $interface, string $storage): string
    {
        $response = $this->getHttpClientWithParams()
            ->post('/api2/json/nodes/{node}/qemu/{server}/move_disk', [
                'disk' => $interface,
                'storage' => $storage,
                'delete' => 1,
            ])
            ->json();

        return (string) $this->getData($response);
    }

    public function setDiskSize(DiskData $disk, int $bytes)
    {
        $kibibytes = floor($bytes / 1024);

        $response = $this->getHttpClientWithParams()
            ->put('/api2/json/nodes/{node}/qemu/{server}/resize', [
                'disk' => $disk->interface->value,
                'size' => "{$kibibytes}K",
            ])
            ->json();

        return $this->getData($response);
    }
}
