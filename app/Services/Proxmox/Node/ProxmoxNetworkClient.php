<?php

namespace App\Services\Proxmox\Node;

use App\Data\Node\Network\NodeBridgeData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxNetworkClient extends ProxmoxClient
{
    /**
     * Bridges a guest can be attached to: Linux and OVS bridges, plus SDN
     * vnets. PVE only reads `/etc/network/interfaces` itself, so a bridge
     * defined in a file it `source`s is missing from this list even though
     * the kernel has it.
     *
     * @return Collection<int, NodeBridgeData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getBridges(): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/network', ['type' => 'any_bridge'])
            ->json();

        return collect($this->getData($response))
            ->map(fn (array $raw) => NodeBridgeData::fromRaw($raw))
            ->filter()
            ->sortBy('name', SORT_NATURAL)
            ->values();
    }
}
