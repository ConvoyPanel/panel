<?php

namespace App\Services\Proxmox\Node;

use App\Data\Node\Updates\InstalledPackagesData;
use App\Data\Node\Updates\PackageUpdateData;
use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

class ProxmoxVersionClient extends ProxmoxClient
{
    private const ENTERPRISE_COMPONENT = 'pve-enterprise';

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
            ->map(fn (array $raw): PackageUpdateData => PackageUpdateData::fromRaw($raw))
            ->values();
    }

    /**
     * The kernel and QEMU the node has.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function getInstalledPackages(): InstalledPackagesData
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/apt/versions')
            ->json();

        return InstalledPackagesData::fromRaw($this->getData($response));
    }

    /**
     * Whether the node has a repository it gets Proxmox VE's packages from. A
     * fresh install has only the enterprise one, which needs a subscription.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function hasRepository(): bool
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/apt/repositories')
            ->json();

        // `pve-enterprise`, `pve-no-subscription` and `pve-test`, on a mirror as well.
        $components = collect($this->getData($response)['files'])
            ->flatMap(fn (array $file) => $file['repositories'])
            ->filter(fn (array $repository): bool => (bool) $repository['Enabled'] && in_array('deb', $repository['Types'], true))
            ->flatMap(fn (array $repository) => $repository['Components'] ?? [])
            ->filter(fn (string $component): bool => str_starts_with($component, 'pve'));

        return $components->contains(fn (string $component): bool => $component !== self::ENTERPRISE_COMPONENT)
            || ($components->isNotEmpty() && $this->hasSubscription());
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function hasSubscription(): bool
    {
        $response = $this->getHttpClientWithParams()
            ->get('/api2/json/nodes/{node}/subscription')
            ->json();

        return strcasecmp((string) $this->getData($response)['status'], 'active') === 0;
    }
}
