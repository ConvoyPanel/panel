<?php

namespace App\Services\Proxmox\Cluster;

use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Proxmox SDN objects. They are cluster-wide, so any member node answers for
 * all of them. Changes reach the nodes' network config only once applied.
 *
 * Every call throws {@see RequestException} or {@see ConnectionException}.
 */
class ProxmoxSdnClient extends ProxmoxClient
{
    /** @return list<string> */
    public function getZoneNames(): array
    {
        $response = $this->getHttpClient()->get('/api2/json/cluster/sdn/zones')->json();

        return collect($this->getData($response))->pluck('zone')->filter()->values()->all();
    }

    /** @return list<string> */
    public function getVnetNames(): array
    {
        $response = $this->getHttpClient()->get('/api2/json/cluster/sdn/vnets')->json();

        return collect($this->getData($response))->pluck('vnet')->filter()->values()->all();
    }

    /**
     * A Simple zone: a bridge per vnet on each listed node, routed by the
     * node itself. Nothing leaves the node at layer 2.
     */
    public function createSimpleZone(string $zone, string $nodeName): void
    {
        $this->getHttpClient()->post('/api2/json/cluster/sdn/zones', [
            'type' => 'simple',
            'zone' => $zone,
            'nodes' => $nodeName,
        ]);
    }

    /**
     * With `isolated`, guests on the vnet reach its gateway and not each other. Proxmox sets that
     * up when a guest starts. It came with Proxmox VE 8.3, and older ones refuse the option.
     */
    public function createVnet(string $vnet, string $zone, bool $isolated = false): void
    {
        $this->getHttpClient()->post('/api2/json/cluster/sdn/vnets', [
            'vnet' => $vnet,
            'zone' => $zone,
            ...($isolated ? ['isolate-ports' => 1] : []),
        ]);
    }

    public function setVnetIsolation(string $vnet, bool $isolated): void
    {
        $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet])
            ->put('/api2/json/cluster/sdn/vnets/{vnet}', ['isolate-ports' => $isolated ? 1 : 0]);
    }

    /**
     * With `snat`, the node masquerades the subnet's traffic out of its
     * default route.
     */
    public function createSubnet(string $vnet, string $cidr, string $gateway, bool $snat): void
    {
        $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet])
            ->post('/api2/json/cluster/sdn/vnets/{vnet}/subnets', [
                'subnet' => $cidr,
                'type' => 'subnet',
                'gateway' => $gateway,
                'snat' => $snat,
            ]);
    }

    /** @return list<string> Subnet ids, `{zone}-{network}-{prefix}`. */
    public function getSubnetIds(string $vnet): array
    {
        $response = $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet])
            ->get('/api2/json/cluster/sdn/vnets/{vnet}/subnets')
            ->json();

        return collect($this->getData($response))->pluck('subnet')->filter()->values()->all();
    }

    /**
     * The gateways of these vnets that the nodes hold themselves. Simple and EVPN zones route on
     * the node; in the others a gateway is another machine's address.
     *
     * @param  list<string>  $vnets
     * @return array<string, list<string>>
     */
    public function getOwnGateways(array $vnets): array
    {
        $routed = collect($this->getData($this->getHttpClient()->get('/api2/json/cluster/sdn/zones')->json()))
            ->whereIn('type', ['simple', 'evpn'])
            ->pluck('zone');

        return collect($this->getData($this->getHttpClient()->get('/api2/json/cluster/sdn/vnets')->json()))
            ->whereIn('vnet', $vnets)
            ->whereIn('zone', $routed)
            ->mapWithKeys(fn (array $vnet): array => [$vnet['vnet'] => $this->getGateways($vnet['vnet'])])
            ->all();
    }

    /** @return list<string> */
    private function getGateways(string $vnet): array
    {
        $response = $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet])
            ->get('/api2/json/cluster/sdn/vnets/{vnet}/subnets')
            ->json();

        return collect($this->getData($response))->pluck('gateway')->filter()->values()->all();
    }

    public function deleteSubnet(string $vnet, string $subnetId): void
    {
        $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet, 'subnet' => $subnetId])
            ->delete('/api2/json/cluster/sdn/vnets/{vnet}/subnets/{subnet}');
    }

    public function deleteVnet(string $vnet): void
    {
        $this->getHttpClient()
            ->withUrlParameters(['vnet' => $vnet])
            ->delete('/api2/json/cluster/sdn/vnets/{vnet}');
    }

    public function deleteZone(string $zone): void
    {
        $this->getHttpClient()
            ->withUrlParameters(['zone' => $zone])
            ->delete('/api2/json/cluster/sdn/zones/{zone}');
    }

    /**
     * Writes the pending SDN config to every node's network config and
     * reloads it. Returns the task's UPID.
     */
    public function apply(): string
    {
        $response = $this->getHttpClient()->put('/api2/json/cluster/sdn')->json();

        return (string) $this->getData($response);
    }
}
