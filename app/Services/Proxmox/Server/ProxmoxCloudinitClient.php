<?php

namespace App\Services\Proxmox\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;

class ProxmoxCloudinitClient extends ProxmoxClient
{
    public function getConfig()
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/config')
            ->json();

        return $this->getData($response);
    }

    public function update(array $params = [])
    {
        $response = $this->getHttpClientWithParams()
            ->post('/api2/json/nodes/{node}/qemu/{server}/config', $params)
            ->json();

        return $this->getData($response);
    }

    /**
     * Rebuild the cloud-init drive from the current config. On a running VM, PVE also swaps the
     * new disc into the drive, so the guest sees it without a restart.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function regenerate(): void
    {
        // An empty object, not the client's default `[]`: PVE wants a JSON object as the body
        // and fails with "Not a HASH reference" on an array.
        $this->getHttpClientWithParams()
            ->put('/api2/json/nodes/{node}/qemu/{server}/cloudinit', (object) [])
            ->json();
    }
}
