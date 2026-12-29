<?php

namespace App\Services\Servers;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Server\GuestIdentityException;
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
        private PendingNetworkService $pendingNetwork,
        private ProxmoxConfigClient $configClient,
        private ServerFirewallService $firewallService,
        private ServerTagService $tagService,
        private GuestIdentityService $identity,
    ) {}

    /**
     * Brings the guest's config in line with the server. $freshGuest is for a guest just built
     * from an image, which also gets its pool's or node's default nameservers; on a built
     * server they are the customer's to change and are left alone.
     *
     * @param  list<string>  $nameservers  For a fresh guest that had its own before a rebuild.
     *
     * @throws GuestIdentityException
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(Server $server, ?callable $onProgress = null, bool $freshGuest = false, array $nameservers = []): void
    {
        if ($onProgress === null) {
            $onProgress = fn (): null => null;
        }

        // A guest that wasn't just made by the panel keeps its UUID, which Windows ties its
        // activation to. One restored from a backup has the UUID of the guest it was taken from.
        $isReplaced = $freshGuest || $server->lifecycle === ServerLifecycle::RESTORING_BACKUP;

        if ($isReplaced) {
            $this->stampIdentity($server);
        } else {
            $this->identity->assertNotReplaced($server);
        }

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

        // The VM that lacked it is gone.
        if ($isReplaced && $server->isNetworkPending()) {
            $server->update(['pending_network' => null]);
        }

        $this->pendingNetwork->write($server);

        if ($freshGuest) {
            $this->firewallService->seedDefaultPolicies($server);
        }
        $onProgress();
    }

    /**
     * Gives a guest just built from an image the nameservers it had before the rebuild, or else
     * the default ones. Without any, Proxmox would hand out the node's own resolvers, which can
     * be ones only the node should reach.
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
     * Runs on every build, rebuild and restore, so the stored value is
     * re-asserted each time rather than only minted once.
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
