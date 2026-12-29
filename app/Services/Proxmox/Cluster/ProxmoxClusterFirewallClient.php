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
     * The names of the cluster's security groups.
     *
     * @return list<string>
     *
     * @throws RequestException
     */
    public function getGroups(): array
    {
        return array_keys($this->getGroupComments());
    }

    /**
     * Each security group's comment, by the group's name.
     *
     * @return array<string, string>
     *
     * @throws RequestException
     */
    public function getGroupComments(): array
    {
        $response = $this->getHttpClient()->get('/api2/json/cluster/firewall/groups')->json();

        return collect($this->list($response))
            ->filter(fn ($group): bool => is_array($group) && filled($group['group'] ?? null))
            ->mapWithKeys(fn (array $group): array => [(string) $group['group'] => (string) ($group['comment'] ?? '')])
            ->all();
    }

    /**
     * @throws RequestException
     */
    public function createGroup(string $group, string $comment): void
    {
        $this->getHttpClient()->post('/api2/json/cluster/firewall/groups', [
            'group' => $group,
            'comment' => $comment,
        ]);
    }

    /**
     * Proxmox refuses this while a rule anywhere still points at the group.
     *
     * @throws RequestException
     */
    public function deleteGroup(string $group): void
    {
        $this->getHttpClient()->delete('/api2/json/cluster/firewall/groups/'.rawurlencode($group));
    }

    /**
     * A group's rules as Proxmox returns them, in order.
     *
     * @return list<array<string, mixed>>
     *
     * @throws RequestException
     */
    public function getGroupRules(string $group): array
    {
        $response = $this->getHttpClient()
            ->get('/api2/json/cluster/firewall/groups/'.rawurlencode($group))
            ->json();

        $rules = array_values(array_filter($this->list($response), 'is_array'));
        usort($rules, fn (array $a, array $b): int => ($a['pos'] ?? 0) <=> ($b['pos'] ?? 0));

        return $rules;
    }

    /**
     * Like a server's rules, a new one goes at the top whatever `pos` says.
     *
     * @throws RequestException
     */
    public function createGroupRule(string $group, array $payload): void
    {
        $this->getHttpClient()->post('/api2/json/cluster/firewall/groups/'.rawurlencode($group), $payload);
    }

    /**
     * @throws RequestException
     */
    public function deleteGroupRule(string $group, int $position): void
    {
        $this->getHttpClient()->delete('/api2/json/cluster/firewall/groups/'.rawurlencode($group).'/'.$position);
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $response): array
    {
        $data = is_array($response) ? ($response['data'] ?? null) : null;

        return is_array($data) ? array_values($data) : [];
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
