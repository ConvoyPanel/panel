<?php

namespace App\Services\Servers;

use App\Data\Server\Eloquent\PrimaryAddressesData;
use App\Data\Server\Proxmox\Config\NetworkDeviceData;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressVersion;
use App\Enums\Server\NetworkDeviceModel;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\ServerFlaggedException;
use App\Jobs\Server\SyncServerFirewallPoliciesJob;
use App\Models\Address;
use App\Models\FirewallPolicy;
use App\Models\NetworkInterface;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Support\MacAddress;

use function array_unique;

class ServerNetworkService
{
    public function __construct(
        private ServerFirewallService $firewallService,
        private CloudinitService $cloudinitService,
        private ProxmoxConfigClient $configClient,
    ) {}

    /**
     * @throws RequestException
     */
    public function syncSettings(Server $server): void
    {
        // A flagged server's placement is unresolved (see
        // ServerPlacementService): the bridge and node this would write
        // through may not be where the guest actually is, and a network
        // config written on stale coordinates is how a survived failover
        // becomes an outage. Refuse loudly rather than sync a guess.
        if ($server->placementInDoubt()) {
            throw new ServerFlaggedException($server);
        }

        $this->firewallService->configureFirewall($server);

        // A new, rebuilt or imported server gets the firewall policies that
        // cover its node, and a moved one those of where it is now.
        if (FirewallPolicy::query()->exists()) {
            SyncServerFirewallPoliciesJob::dispatch($server->id)->afterCommit();
        }

        $this->firewallService->clearIpsets($server);
        $this->lockServerAddresses($server);

        $this->syncCloudinitIpConfig($server);

        $this->syncNetworkDeviceConfig($server);
    }

    /**
     * The NIC a guest is created with.
     *
     * A clone inherited `net0` from its template. A guest built from an image
     * is assembled from arguments, so it has no NIC unless the create call
     * passes one, and syncSettings() only corrects NICs that already exist.
     * This is the device that sync would converge on, so the configure step
     * that follows the build has nothing left to change.
     *
     * Null when the server has no network interface and no address that
     * leads to one: there is no bridge to attach it to.
     */
    public function initialNetworkDevice(Server $server): ?NetworkDeviceData
    {
        ['macAddress' => $macAddress, 'bridge' => $bridge, 'vlanTag' => $vlanTag] = $this->desiredDeviceSettings($server);

        if ($bridge === null) {
            return null;
        }

        return new NetworkDeviceData(
            id: 0,
            model: NetworkDeviceModel::VIRTIO,
            macAddress: $macAddress,
            bridge: $bridge,
            vlanTag: $vlanTag,
            isFirewallEnabled: true,
            rateLimit: null,
            packetQueueCount: null,
            mtu: null,
            isLinkDown: null,
            vlanTrunks: null,
        );
    }

    /**
     * MAC, bridge and VLAN tag the server's NICs should have.
     *
     * @return array{macAddress: ?string, bridge: ?string, hasDesiredVlanTag: bool, vlanTag: ?int}
     */
    private function desiredDeviceSettings(Server $server): array
    {
        $primaryAddresses = $this->getPrimaryAddresses($server);

        $ipv4 = $primaryAddresses->ipv4;
        $ipv6 = $primaryAddresses->ipv6;
        $macAddress = ($ipv4 instanceof Address ? $ipv4->mac_address : null)
            ?? ($ipv6 instanceof Address ? $ipv6->mac_address : null);
        $ipv4Interface = $ipv4?->networkInterfaces()->first();
        $ipv6Interface = $ipv6?->networkInterfaces()->first();
        $networkInterface = $server->networkInterface instanceof NetworkInterface
            ? $server->networkInterface
            : (($ipv4Interface instanceof NetworkInterface ? $ipv4Interface : null)
                ?? ($ipv6Interface instanceof NetworkInterface ? $ipv6Interface : null));

        $tag = $networkInterface instanceof NetworkInterface
            ? ($server->vlan_tag ?? $networkInterface->vlan_tag)
            : null;
        $isVlanAware = (bool) $networkInterface?->is_vlan_aware;

        return [
            'macAddress' => $macAddress,
            'bridge' => $networkInterface?->name,
            // A tagged server on a bridge Proxmox no longer reports as
            // VLAN-aware keeps whatever tag its NIC has. Stripping it would
            // move the guest onto the untagged network; the Network page shows
            // the server instead, for an admin to sort out.
            'hasDesiredVlanTag' => $networkInterface instanceof NetworkInterface
                && ($isVlanAware || $tag === null),
            'vlanTag' => $isVlanAware ? $tag : null,
        ];
    }

    /**
     * @throws RequestException
     */
    private function syncNetworkDeviceConfig(Server $server): void
    {
        [
            'macAddress' => $macAddress,
            'bridge' => $bridge,
            'hasDesiredVlanTag' => $hasDesiredVlanTag,
            'vlanTag' => $vlanTag,
        ] = $this->desiredDeviceSettings($server);

        $config = $this->configClient->setServer($server)->getConfig();

        // Skip NICs already in the desired state so we don't rewrite them.
        // Firewall isn't the only field we set here — a NIC could be firewalled
        // but still need its mac/bridge corrected — so a device is only
        // redundant when every managed field would be unchanged.
        $devicesToUpdate = $config->networkDevices
            ->filter(function (NetworkDeviceData $device) use ($macAddress, $bridge, $hasDesiredVlanTag, $vlanTag) {
                $needsFirewall = $device->isFirewallEnabled !== true;
                $needsMac = $macAddress !== null && ! MacAddress::same($macAddress, $device->macAddress);
                $needsBridge = $bridge !== null && $bridge !== $device->bridge;
                $needsVlanTag = $hasDesiredVlanTag && $vlanTag !== $device->vlanTag;

                return $needsFirewall || $needsMac || $needsBridge || $needsVlanTag;
            });

        // Nothing to change — skip the write entirely rather than POST an
        // empty (digest-only) config update.
        if ($devicesToUpdate->isEmpty()) {
            return;
        }

        $networkDevices = $devicesToUpdate
            ->map(function (NetworkDeviceData $device) use ($macAddress, $bridge, $hasDesiredVlanTag, $vlanTag) {
                $device->isFirewallEnabled = true;
                $device->macAddress = $macAddress ?? $device->macAddress;
                $device->bridge = $bridge ?? $device->bridge;
                if ($hasDesiredVlanTag) {
                    $device->vlanTag = $vlanTag;
                }

                return $device->toProxmoxString();
            })
            ->reduce(function (array $carry, array $item) {
                [$id, $config] = $item;
                $carry[$id] = $config;

                return $carry;
            }, []);

        $this->configClient->update($networkDevices, $config->digest);
    }

    /**
     * @throws RequestException
     */
    private function syncCloudinitIpConfig(Server $server): void
    {
        $primaryAddresses = $this->getPrimaryAddresses($server);

        $this->cloudinitService->setIpConfig($server, $primaryAddresses->ipv4, $primaryAddresses->ipv6);
    }

    /**
     * @throws RequestException
     */
    private function lockServerAddresses(Server $server): void
    {
        $addresses = array_unique($server->addresses()->pluck('ip')->all());

        $this->configClient
            ->setServer($server)
            ->getConfig()
            ->networkDevices
            ->each(
                /**
                 * @throws RequestException
                 */
                function (NetworkDeviceData $device) use ($server, $addresses) {
                    [$deviceId, $_] = $device->toProxmoxString();
                    $this->firewallService->lockIps(
                        $server,
                        $addresses,
                        "ipfilter-$deviceId",
                    );
                });
    }

    public function getPrimaryAddresses(Server $server): PrimaryAddressesData
    {
        return new PrimaryAddressesData(
            ipv4: $server->primaryIPv4Address ?? $server->addresses()
                ->whereHas('addressBlock', fn ($query) => $query->where('version', 'ipv4'))
                ->first(),
            ipv6: $server->primaryIPv6Address ?? $server->addresses()
                ->whereHas('addressBlock', fn ($query) => $query->where('version', 'ipv6'))
                ->first(),
        );
    }

    /**
     * Allocates the addresses to the server. Changes do not fully activate without running syncSettings().
     * Also, you better fucking make sure that the addresses are accessible to the server's node.
     *
     * @param  int[]|Address[]  $addresses
     */
    public function syncAddresses(Server $server, array $addresses): void
    {
        // Normalize input: get array of address IDs
        $addressIds = collect($addresses)->map(function ($address) {
            return $address instanceof Address ? $address->id : $address;
        })->unique()->values()->all();

        // Get current address IDs attached to this server
        $currentAddresses = $server->addresses()->pluck('id')->toArray();

        // Determine which addresses to add and remove
        $addressesToAdd = array_diff($addressIds, $currentAddresses);
        $addressesToRemove = array_diff($currentAddresses, $addressIds);

        // Attach new addresses. The `state = available` guard means a reserved address is never
        // silently assigned (reserved is fully locked), and it flips available -> assigned.
        if (! empty($addressesToAdd)) {
            Address::query()
                ->where('state', AddressState::Available)
                ->whereIn('id', $addressesToAdd)
                ->update(['server_id' => $server->id, 'state' => AddressState::Assigned, 'state_reason' => null]);
        }

        // Detach addresses no longer associated (assigned -> available).
        if (! empty($addressesToRemove)) {
            Address::query()
                ->where('server_id', $server->id)
                ->whereIn('id', $addressesToRemove)
                ->update(['server_id' => null, 'state' => AddressState::Available, 'state_reason' => null]);
        }

        $this->keepPrimaryAddressesHeld($server);
    }

    /**
     * Points the server's primary IPv4 and IPv6 at addresses it holds.
     *
     * The guest's cloud-init config and its NIC's MAC come from the primaries,
     * and a primary is read by its id, so one the server gave up would still
     * be configured on the guest. A primary the server still holds stays;
     * otherwise the lowest address of that version it holds takes its place.
     */
    public function keepPrimaryAddressesHeld(Server $server): void
    {
        $held = $server->addresses()->with('addressBlock')->orderBy('ip')->get();

        $pick = function (?int $current, AddressVersion $version) use ($held): ?int {
            $ofVersion = $held->filter(fn (Address $address) => $address->version === $version);

            return $ofVersion->contains('id', $current) ? $current : $ofVersion->first()?->id;
        };

        $server->update([
            'primary_ipv4_address_id' => $pick($server->primary_ipv4_address_id, AddressVersion::IPv4),
            'primary_ipv6_address_id' => $pick($server->primary_ipv6_address_id, AddressVersion::IPv6),
        ]);

        $server->unsetRelation('primaryIPv4Address');
        $server->unsetRelation('primaryIPv6Address');
    }
}
