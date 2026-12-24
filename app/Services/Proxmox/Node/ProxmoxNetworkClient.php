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

    /**
     * Everything `/etc/network/interfaces` sets up, as Proxmox lists it: bridges, ports and
     * VLANs. SDN vnets aren't in it.
     *
     * @return Collection<int, array<string, mixed>>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getInterfaces(): Collection
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/network')
            ->json();

        return collect((array) $this->getData($response))
            ->filter(fn (mixed $raw) => is_array($raw) && is_string($raw['iface'] ?? null))
            ->values();
    }

    /**
     * Whether an interface runs commands of the admin's own when it comes up.
     * Proxmox lists the lines of `/etc/network/interfaces` it doesn't know as
     * options.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function hasInterfaceCommands(): bool
    {
        return $this->getInterfaces()
            ->flatMap(fn (array $raw) => [...($raw['options'] ?? []), ...($raw['options6'] ?? [])])
            ->contains(fn (mixed $line) => is_string($line) && preg_match('/^\s*(pre-up|up|post-up)\s/', $line) === 1);
    }

    /**
     * The node's own resolvers, which Proxmox writes into a guest's cloud-init when the guest
     * names none of its own.
     *
     * @return list<string>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getDnsServers(): array
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/dns')
            ->json();

        $data = $this->getData($response);

        return collect(['dns1', 'dns2', 'dns3'])
            ->map(fn (string $key) => $data[$key] ?? null)
            ->filter(fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false)
            ->values()
            ->all();
    }
}
