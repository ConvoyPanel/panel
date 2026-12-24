<?php

namespace App\Services\Proxmox\Node;

use App\Data\Node\Updates\PackageUpdateData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxVersionClient extends ProxmoxClient
{
    /**
     * The installed Proxmox VE, such as `9.2.2`: the version of its
     * `pve-manager` package.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getVersion(): string
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/version')
            ->json();

        return (string) $this->getData($response)['version'];
    }

    /**
     * What `apt` would upgrade. Proxmox refreshes the package lists once a day
     * and answers from them, so this reaches no repository.
     *
     * @return Collection<int, PackageUpdateData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getPackageUpdates(): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/apt/update')
            ->json();

        return collect($this->getData($response))
            ->map(fn (array $raw) => PackageUpdateData::fromRaw($raw))
            ->values();
    }
}
