<?php

namespace App\Services\Servers;

use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use Illuminate\Http\Client\ConnectionException;

readonly class VmSyncService
{
    public function __construct(
        private AllocationService $allocationService,
        private CloudinitService $cloudinitService,
        private ServerNetworkService $networkService,
        private ProxmoxConfigClient $configClient,
        private ServerFirewallService $firewallService,
        private ServerTagService $tagService,
    ) {}

    /**
     * Brings the guest's config in line with the server. $freshGuest is for a guest just built
     * from an image, which also gets its pool's or node's default nameservers; on a built
     * server they are the customer's to change and are left alone.
     *
     * @param  list<string>  $nameservers  For a fresh guest that had its own before a rebuild.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(Server $server, ?callable $onProgress = null, bool $freshGuest = false, array $nameservers = []): void
    {
        if ($onProgress === null) {
            $onProgress = fn () => null;
        }

        $this->stampIdentity($server);
        $this->tagService->syncToProxmox($server);

        $this->allocationService->syncSettings($server);
        $onProgress();

        // Materialize any secondary data disks (each on its own storage) after
        // the primary/clone is in place.
        $this->allocationService->syncDisks($server);

        $this->cloudinitService->setHostname($server, $server->hostname);

        if ($freshGuest) {
            $this->applyNameservers($server, $nameservers);
        }
        $onProgress();

        $this->networkService->syncSettings($server);

        if ($freshGuest) {
            $this->firewallService->seedDefaultPolicies($server);
        }
        $onProgress();
    }

    /**
     * Gives a guest just built from an image the nameservers it had before the rebuild, or else
     * the ones its pool or node sets. With none set, the image's own setting stays, and without
     * one Proxmox hands out the node's resolvers.
     *
     * @param  list<string>  $nameservers
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function applyNameservers(Server $server, array $nameservers): void
    {
        $nameservers = $nameservers ?: $this->cloudinitService->defaultNameservers(
            $server,
            $this->networkService->getPrimaryAddresses($server),
        );

        if ($nameservers !== []) {
            $this->cloudinitService->setNameservers($server, $nameservers);
        }
    }

    /**
     * Writes the server's identity into the guest's `smbios1` config, where it
     * travels with the config file through migrations and HA recovery and lets
     * the placement reconciler confirm "same guest, new node" before touching
     * `node_id` (see ServerPlacementService).
     *
     * Runs on every build and rebuild: a rebuild is a fresh clone carrying a
     * freshly generated PVE uuid, so the stored value is re-asserted each time
     * rather than only minted once.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function stampIdentity(Server $server): void
    {
        $current = $this->configClient->setServer($server)->getRawConfig()['smbios1'] ?? '';
        $smbios = $server->smbiosConfig($current);

        // Proxmox can hand the fields back in another order, which isn't a difference.
        if ($this->sortedFields($smbios) !== $this->sortedFields($current)) {
            $this->configClient->update(['smbios1' => $smbios]);
        }
    }

    /** @return list<string> */
    private function sortedFields(string $propertyList): array
    {
        $fields = explode(',', $propertyList);
        sort($fields);

        return $fields;
    }
}
