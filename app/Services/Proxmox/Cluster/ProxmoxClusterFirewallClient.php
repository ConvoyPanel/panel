<?php

namespace App\Services\Proxmox\Cluster;

use App\Exceptions\Proxmox\RequestException;
use App\Services\Proxmox\ProxmoxClient;

/**
 * The datacenter firewall and each member's host firewall, read and written
 * through one member's API. `/etc/pve` is shared, so any member answers for
 * the whole cluster, and a host's options can be set through another member.
 *
 * Options Proxmox has no value for are left out of its answers, so these
 * return what is set and nothing else: a missing key is Proxmox's default.
 */
class ProxmoxClusterFirewallClient extends ProxmoxClient
{
    /**
     * @return array<string, mixed>
     *
     * @throws RequestException
     */
    public function getClusterOptions(): array
    {
        $response = $this->getHttpClient()->get('/api2/json/cluster/firewall/options')->json();

        return $this->options($response);
    }

    /**
     * @throws RequestException
     */
    public function updateClusterOptions(array $payload): void
    {
        $this->getHttpClient()->put('/api2/json/cluster/firewall/options', $payload);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RequestException
     */
    public function getHostOptions(string $nodeName): array
    {
        $response = $this->getHttpClient()
            ->get('/api2/json/nodes/'.rawurlencode($nodeName).'/firewall/options')
            ->json();

        return $this->options($response);
    }

    /**
     * @throws RequestException
     */
    public function updateHostOptions(string $nodeName, array $payload): void
    {
        $this->getHttpClient()->put('/api2/json/nodes/'.rawurlencode($nodeName).'/firewall/options', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function options(mixed $response): array
    {
        $data = is_array($response) ? ($response['data'] ?? null) : null;

        return is_array($data) ? $data : [];
    }
}
