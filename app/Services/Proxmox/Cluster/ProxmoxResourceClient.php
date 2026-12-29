<?php

namespace App\Services\Proxmox\Cluster;

use App\Data\Cluster\ClusterResourceSnapshot;
use App\Data\Cluster\NodeResourceData;
use App\Data\Cluster\ServerResourceData;
use App\Data\Cluster\StorageResourceData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

use function array_filter;

class ProxmoxResourceClient extends ProxmoxClient
{
    /**
     * @return Collection<int, ServerResourceData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getResources(): Collection
    {
        $servers = array_filter($this->fetchResources(), function (array $resource) {
            return Arr::get($resource, 'type') === 'qemu';
        });

        return ServerResourceData::collect($servers, Collection::class);
    }

    /**
     * The virtual machines and how many containers there are next to them, from one request.
     *
     * @return array{0: Collection<int, ServerResourceData>, 1: int}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getGuests(): array
    {
        $resources = collect($this->fetchResources())->groupBy(fn (array $resource) => Arr::get($resource, 'type'));

        return [
            ServerResourceData::collect($resources->get('qemu', collect())->all(), Collection::class),
            $resources->get('lxc', collect())->count(),
        ];
    }

    /**
     * Decode the host and guest rows from one request for the scheduled poller.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getResourceSnapshot(): ClusterResourceSnapshot
    {
        $resources = $this->fetchResources();

        $nodes = array_filter(
            $resources,
            fn (array $resource): bool => Arr::get($resource, 'type') === 'node',
        );
        $servers = array_filter(
            $resources,
            fn (array $resource): bool => Arr::get($resource, 'type') === 'qemu',
        );
        $storages = array_filter(
            $resources,
            fn (array $resource): bool => Arr::get($resource, 'type') === 'storage',
        );

        return new ClusterResourceSnapshot(
            nodes: NodeResourceData::collect($nodes, Collection::class),
            servers: ServerResourceData::collect($servers, Collection::class),
            storages: StorageResourceData::collect($storages, Collection::class),
        );
    }

    /**
     * Every VMID in use in the cluster, by VMs and containers alike: Proxmox
     * numbers both from one sequence.
     *
     * @return list<int>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getGuestIds(): array
    {
        return array_values(array_unique(array_map(
            fn (array $guest): int => (int) $guest['vmid'],
            $this->fetchGuests(),
        )));
    }

    /**
     * The cluster's resource entry for the VM or container with VMID, or null
     * when there is none. Carries its `name`, its `node`, and its `lock` while
     * it has one, such as `create` while it is being made.
     *
     * @return ?array<string, mixed>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getGuest(int $vmid): ?array
    {
        return Arr::first($this->fetchGuests(), fn (array $guest): bool => (int) $guest['vmid'] === $vmid);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function fetchGuests(): array
    {
        $response = $this->getHttpClient()
            ->get('/api2/json/cluster/resources', ['type' => 'vm'])
            ->json();

        $resources = $this->getData($response);

        if (! is_array($resources)) {
            throw new \UnexpectedValueException('Proxmox answered the guest list with something other than a list.');
        }

        return array_values(array_filter(
            $resources,
            fn ($resource): bool => is_array($resource) && Arr::has($resource, 'vmid'),
        ));
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchResources(): array
    {
        $response = $this->getHttpClient()
            ->get('/api2/json/cluster/resources')
            ->json();

        return $this->getData($response);
    }
}
