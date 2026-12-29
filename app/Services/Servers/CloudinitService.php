<?php

namespace App\Services\Servers;

use App\Data\Server\Eloquent\PrimaryAddressesData;
use App\Data\Server\Proxmox\Config\IpConfigData;
use App\Data\Server\Proxmox\Config\NetworkDeviceData;
use App\Data\Server\Proxmox\Config\ServerConfigData;
use App\Enums\Server\PendingChange;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Address;
use App\Models\Server;
use App\Services\Nodes\NodeNameservers;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Settings\NameserverSettings;
use App\Support\StoredData;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use IPLib\Address\AddressInterface;

use function in_array;
use function str_contains;

/**
 * Service for managing cloud-init configurations in Proxmox servers.
 *
 * @see https://pve.proxmox.com/pve-docs/api-viewer/#/nodes/%7Bnode%7D/qemu/%7Bvmid%7D/config
 */
class CloudinitService
{
    public function __construct(
        private ProxmoxConfigClient $configClient,
        private NameserverSettings $settings,
        private NodeNameservers $nodeNameservers,
        private PendingRestartService $pendingRestart,
    ) {}

    /**
     * Sets the guest's name, and the search domain it goes with.
     *
     * The search domain is the hostname without its first label. Given a single-label name,
     * Proxmox makes the guest's full name by adding the search domain to it, so a search domain
     * that repeats the hostname gives a guest called `web1` the name `web1.web1`.
     *
     * @throws RequestException
     */
    public function setHostname(Server $server, string $hostname): void
    {
        $searchDomain = str_contains($hostname, '.') ? Str::after($hostname, '.') : null;

        $previous = $hostname;

        $this->configClient->setServer($server)->modify(function (ServerConfigData $config) use ($hostname, $searchDomain, &$previous) {
            $previous = $config->name;
            // Write only what differs.
            $payload = $config->name === $hostname ? [] : ['name' => $hostname];
            $current = $config->cloudinit->searchDomain;

            if ($searchDomain !== null && $current !== $searchDomain) {
                $payload['searchdomain'] = $searchDomain;
            }

            // Cleared only when it's the hostname this service used to write there. Any other
            // was set by someone.
            if ($searchDomain === null && $current !== null && in_array($current, [$config->name, $hostname], true)) {
                $payload['delete'] = 'searchdomain';
            }

            return $payload;
        });

        if ($previous !== $hostname) {
            $this->pendingRestart->cloudinitChanged($server, PendingChange::HOSTNAME, $previous, $hostname);
        }
    }

    /**
     * @return list<string>
     *
     * @throws RequestException
     */
    public function getNameservers(Server $server): array
    {
        return $this->configClient->setServer($server)->getConfig()->nameservers
            ->map(fn (AddressInterface $address): string => (string) $address)
            ->values()
            ->all();
    }

    /**
     * The nameservers a server is built with: those of the pool its primary address comes from
     * (IPv4 first), else its node's, else the panel's. A list with none the server could reach
     * is passed over.
     *
     * @return list<string>
     */
    public function defaultNameservers(Server $server, PrimaryAddressesData $primary): array
    {
        $candidates = [
            $primary->ipv4?->addressBlock?->addressBlockGroup?->nameservers,
            $primary->ipv6?->addressBlock?->addressBlockGroup?->nameservers,
            $server->node->nameservers,
            // As many as a guest's resolver reads.
            array_slice($this->reachable([...$this->settings->ipv4, ...$this->settings->ipv6], $server, $primary), 0, 3),
        ];

        foreach ($candidates as $nameservers) {
            $reachable = $this->reachable($nameservers ?? [], $server, $primary);

            if ($reachable !== []) {
                return $reachable;
            }
        }

        return [];
    }

    /**
     * Those of an address family the server has, and not the node's if it is kept off that. One
     * without an address may get one another way, so any family will do.
     *
     * @param  array<array-key, string>  $nameservers
     * @return list<string>
     */
    private function reachable(array $nameservers, Server $server, PrimaryAddressesData $primary): array
    {
        $interface = $server->networkInterface;
        $isKeptOff = $interface !== null && ($interface->is_node_blocked || $interface->is_node_block_waiting);
        $hasNone = $primary->ipv4 === null && $primary->ipv6 === null;

        return array_values(array_filter(
            $nameservers,
            fn (string $nameserver): bool => ($hasNone
                || (str_contains($nameserver, ':') ? $primary->ipv6 : $primary->ipv4) !== null)
                && ! ($isKeptOff && $this->nodeNameservers->isCutOff($server->node, $nameserver)),
        ));
    }

    /** @param  list<string>  $nameservers */
    public function setNameservers(Server $server, array $nameservers): void
    {
        $previous = $this->getNameservers($server);

        if ($previous === $nameservers) {
            return;
        }

        $payload = [
            ...(count($nameservers) > 0 ? ['nameserver' => implode(' ', $nameservers)] : []),
            ...(count($nameservers) === 0 ? ['delete' => 'nameserver'] : []),
        ];

        $this->configClient->setServer($server)->update($payload);

        $this->pendingRestart->cloudinitChanged($server, PendingChange::NAMESERVERS, $previous, $nameservers);
    }

    /**
     * Updates the IP configuration for a server in Proxmox.
     * Configures IPv4 and IPv6 addresses with their respective gateways.
     *
     * @throws RequestException
     */
    public function setIpConfig(Server $server, ?Address $ipv4, ?Address $ipv6): void
    {
        $payload = [];

        if ($ipv4) {
            $payload[] = "ip={$ipv4->ip}/{$ipv4->prefix_length}";
            $payload[] = 'gw='.$ipv4->gateway;
        }

        if ($ipv6) {
            $payload[] = "ip6={$ipv6->ip}/{$ipv6->prefix_length}";
            $payload[] = 'gw6='.$ipv6->gateway;
        }

        $payload = Arr::join($payload, ',');

        // Parse our own desired string through the same codec as the stored config,
        // so the comparison is order/format-insensitive, and skip NICs that are
        // already at the target ipconfig (avoids a redundant Configure task).
        $desired = IpConfigData::fromString($payload);

        $previous = null;

        $this->configClient->setServer($server)->modify(function (ServerConfigData $config) use ($desired, $payload, &$previous) {
            $stale = $config->networkDevices->filter(function (NetworkDeviceData $device) use ($config, $desired) {
                $current = $config->cloudinit->ipConfigs->get($device->id);

                return $current === null || $current->toArray() !== $desired->toArray();
            });

            $previous = $stale->isEmpty()
                ? null
                : (($current = $config->cloudinit->ipConfigs->get($stale->first()->id)) ? StoredData::toArray($current) : []);

            return $stale
                ->mapWithKeys(fn (NetworkDeviceData $device): array => ["ipconfig$device->id" => $payload])
                ->all();
        });

        if ($previous !== null) {
            $this->pendingRestart->cloudinitChanged($server, PendingChange::ADDRESSES, $previous, StoredData::toArray($desired));
        }
    }
}
