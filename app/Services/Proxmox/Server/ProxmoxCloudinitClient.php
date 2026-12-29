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

    /**
     * The nameservers on the cloud-init drive the guest last started with, and those it gets with
     * its next start. Null stands for the node's own, which Proxmox fills in when none are set.
     *
     * @return array{current: ?list<string>, next: ?list<string>}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getNameservers(): array
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/qemu/{server}/cloudinit')
            ->json();

        $row = collect((array) $this->getData($response))->firstWhere('key', 'nameserver') ?? [];
        $parse = fn (?string $list): ?array => $list === null
            ? null
            : (preg_split('/[\s,;]+/', $list, flags: PREG_SPLIT_NO_EMPTY) ?: []);

        // `value` is what the drive was made with, `pending` what changed since. A setting that
        // was added since has no `value`; one that was taken off doesn't say what it was.
        return [
            'current' => $parse($row['value'] ?? null),
            'next' => $parse($row['pending'] ?? $row['value'] ?? null),
        ];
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
