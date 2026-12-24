<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ServerResourceData;
use App\Data\Node\Network\NodeAccessData;
use App\Data\Node\Network\NodeDnsClientData;
use App\Enums\Node\Network\NodeAccess;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Models\AddressBlock;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Anchor\GuestNetworkSettings;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Cluster\ProxmoxSdnClient;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use App\Services\Proxmox\Server\ProxmoxCloudinitClient;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps servers off their node. On a bridge the node routes for, they reach its SSH, Proxmox,
 * Anchor and tailnet; the node's Anchor blocks that for the bridges marked here.
 *
 * Networks Convoy made are blocked by default, and the admin decides for the others. A server
 * that uses the node for DNS would lose it, so a block can wait until none does.
 */
class NodeAccessService
{
    public function __construct(
        private ProxmoxNetworkClient $network,
        private ProxmoxSdnClient $sdn,
        private ProxmoxResourceClient $resources,
        private ProxmoxCloudinitClient $cloudinit,
        private CloudinitService $cloudinitService,
        private ServerNetworkService $serverNetwork,
        private NodeNameservers $nameservers,
        private GuestNetworkSettings $settings,
    ) {}

    /**
     * Read which of the node's own interfaces its servers can reach it through.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function refresh(Node $node): void
    {
        $listed = $this->network->setNode($node)->getInterfaces();
        $interfaces = $node->networkInterfaces()
            ->with(['vlans', 'addressBlockGroups'])
            ->get();
        NetworkInterface::loadVlanUsage($interfaces);

        $vnets = $interfaces
            ->reject(fn (NetworkInterface $interface) => $interface->isManagedNat())
            ->pluck('name')
            ->diff($listed->pluck('iface'));
        $gateways = $vnets->isEmpty() ? [] : $this->vnetGateways($node, $vnets->values()->all());

        // Where an address without a gateway is, the node is on the servers' network. The interface
        // with the gateway is its way out, which every machine there can reach it by anyway.
        $routed = $listed->filter(fn (array $raw) => $this->addressesOf($raw) !== []
            && blank($raw['gateway'] ?? null)
            && blank($raw['gateway6'] ?? null));

        foreach ($interfaces as $interface) {
            $interface->node_interfaces = match (true) {
                $interface->isManagedNat(), ($gateways[$interface->name] ?? []) !== [] => [$interface->name],
                $gateways === null && $vnets->contains($interface->name) => $interface->node_interfaces,
                default => $routed
                    ->filter(fn (array $raw) => $raw['iface'] === $interface->name || $this->isVlanOf($raw, $interface))
                    ->pluck('iface')
                    ->values()
                    ->all(),
            };

            if ($interface->isDirty('node_interfaces')) {
                $interface->save();
            }
        }

        $node->network_addresses = $listed
            ->flatMap(fn (array $raw) => $this->addressesOf($raw))
            ->merge(collect($gateways ?? [])->flatten())
            // On a network Convoy made, the pool's gateway is the node.
            ->merge(AddressBlock::query()
                ->whereHas('addressBlockGroup', fn ($pools) => $pools->whereIn('nat_network_id', $interfaces->pluck('id')))
                ->pluck('gateway'))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        if ($node->isDirty('network_addresses')) {
            $node->save();
        }
    }

    /**
     * Gives each interface of a node's list what its servers can reach.
     *
     * @param  iterable<NetworkInterface>  $interfaces
     */
    public function describe(Node $node, iterable $interfaces): void
    {
        $canBlock = $node->anchorCan(GuestNetworkSettings::CAPABILITY);
        $revision = $canBlock ? ($this->settings->for($node)['revision'] ?? null) : null;

        foreach ($interfaces as $interface) {
            $names = $interface->node_interfaces ?: [$interface->name];
            $report = $node->agent_guest_networks;
            $rule = collect($node->agent_tailnet_exposed ?? [])
                ->first(fn (array $exposed) => in_array($exposed['bridge'], $names, true))['rule'] ?? null;
            $isReachable = $interface->isManagedNat() || $rule !== null || ($interface->node_interfaces ?? []) !== [];

            $error = collect($report['refused'] ?? [])
                ->first(fn (array $refused) => in_array($refused['bridge'], $names, true))['reason']
                ?? $report['error'] ?? null;
            $state = match (true) {
                $interface->is_missing => NodeAccess::NONE,
                $canBlock && $interface->is_node_blocked => NodeAccess::BLOCKED,
                $canBlock && $interface->is_node_block_waiting => NodeAccess::WAITING,
                $isReachable => NodeAccess::OPEN,
                default => NodeAccess::NONE,
            };

            if ($state === NodeAccess::BLOCKED) {
                $state = match (true) {
                    ($report['revision'] ?? null) !== $revision => NodeAccess::BLOCKING,
                    $error !== null => NodeAccess::FAILED,
                    default => NodeAccess::BLOCKED,
                };
            }

            $interface->nodeAccess = new NodeAccessData(
                state: $state,
                error: $state === NodeAccess::FAILED ? $error : null,
                canBlock: $canBlock,
                waitingServersCount: $state === NodeAccess::WAITING ? $this->countWaitingFor($interface) : 0,
                allowedAddresses: $interface->node_access_allowed ?? [],
                tailnetRule: $rule,
                isSeparationIncomplete: $interface->is_isolated && ! $interface->is_missing
                    && (! $node->anchorCan(GuestNetworkSettings::ISOLATION_CAPABILITY) || $error !== null),
            );
        }
    }

    /**
     * The servers on the bridge that couldn't look up names once it is blocked: the nameservers
     * they run with, or get with their next start, are the node's or in its tailnet.
     *
     * @return Collection<int, NodeDnsClientData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function dnsClients(NetworkInterface $interface): Collection
    {
        /** @var Node $node */
        $node = $interface->node;
        $servers = $interface->servers()->orderBy('name')->get()->filter(fn (Server $server) => $server->hasGuest());

        if ($servers->isEmpty()) {
            return collect();
        }

        $guests = $this->resources->setNode($node)->getResources()->keyBy('vmid');
        $own = $this->network->setNode($node)->getDnsServers();

        return $servers
            ->map(fn (Server $server) => $guests->has($server->vmid)
                ? $this->dnsClient($interface, $server->setRelation('node', $node), $guests->get($server->vmid), $own)
                : null)
            ->filter()
            ->values();
    }

    /**
     * Block the bridge now, or as soon as none of its servers uses the node for DNS.
     *
     * @param  list<string>  $allowedAddresses
     *
     * @throws RefusedException
     */
    public function block(NetworkInterface $interface, array $allowedAddresses, bool $replaceNameservers): void
    {
        /** @var Node $node */
        $node = $interface->node;

        if (! $node->anchorCan(GuestNetworkSettings::CAPABILITY)) {
            throw RefusedException::conflict('anchor_too_old', __('Update Anchor on :node first. The version there can\'t block this.', ['node' => $node->name]));
        }

        $interface->update([
            'is_node_blocked' => ! $replaceNameservers,
            'is_node_block_waiting' => $replaceNameservers,
            'node_block_waits' => null,
            'node_access_allowed' => $allowedAddresses,
        ]);

        ReconcileNodeAccessJob::dispatch($node->id, $replaceNameservers ? $interface->id : null);
    }

    public function allow(NetworkInterface $interface): void
    {
        $interface->update([
            'is_node_blocked' => false,
            'is_node_block_waiting' => false,
            'node_block_waits' => null,
        ]);

        ReconcileNodeAccessJob::dispatch($interface->node_id);
    }

    /**
     * Gives the servers that use the node for DNS the nameservers a new server would get. Each
     * uses them from its next start. One that can't be changed keeps its own, and stays on the
     * list of those the block waits for.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function replaceNameservers(NetworkInterface $interface): void
    {
        $clients = $this->dnsClients($interface)->reject(fn (NodeDnsClientData $client) => $client->isRestartPending);

        Server::query()->findMany($clients->pluck('id'))->each(function (Server $server) use ($interface) {
            try {
                $this->cloudinitService->setNameservers(
                    $server->setRelation('node', $interface->node)->setRelation('networkInterface', $interface),
                    $this->cloudinitService->defaultNameservers($server, $this->serverNetwork->getPrimaryAddresses($server)),
                );
            } catch (Throwable $e) {
                Log::warning('Could not give a server other nameservers.', [
                    'server_id' => $server->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * Start the blocks that wait, where no server uses the node for DNS anymore.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function settle(Node $node): void
    {
        if (! $node->anchorCan(GuestNetworkSettings::CAPABILITY)) {
            return;
        }

        foreach ($node->networkInterfaces()->where('is_node_block_waiting', true)->get() as $interface) {
            $seen = $interface->node_block_waits ?? [];
            $clients = $this->dnsClients($interface->setRelation('node', $node));

            $interface->update($clients->isEmpty()
                ? ['is_node_blocked' => true, 'is_node_block_waiting' => false, 'node_block_waits' => null]
                : ['node_block_waits' => $clients->mapWithKeys(fn (NodeDnsClientData $client) => [
                    // From here on it has to start once more.
                    $client->id => $client->isRestartPending && isset($seen[$client->id])
                        ? $seen[$client->id]
                        : now()->getTimestamp(),
                ])->all()]);
        }
    }

    /** Whether the node's Anchor has yet to say that it took up what the panel sends now. */
    public function isUnconfirmed(Node $node): bool
    {
        $settings = $this->settings->for($node);

        return $settings !== null && ($node->agent_guest_networks['revision'] ?? null) !== $settings['revision'];
    }

    /** @param  list<string>  $own  The node's own nameservers. */
    private function dnsClient(NetworkInterface $interface, Server $server, ServerResourceData $guest, array $own): ?NodeDnsClientData
    {
        /** @var Node $node */
        $node = $server->node;

        try {
            $nameservers = $this->cloudinit->setServer($server)->getNameservers();
        } catch (Throwable $e) {
            Log::warning('Could not read a server\'s nameservers.', ['server_id' => $server->id, 'error' => $e->getMessage()]);

            // As good as one that does: the block takes its DNS away if it is one.
            return new NodeDnsClientData($server->id, $server->uuid, $server->name, [], false);
        }

        $cutOff = fn (?array $list) => array_values(array_filter(
            $list ?? $own,
            fn (string $nameserver) => $this->nameservers->isCutOff($node, $nameserver),
        ));
        $next = $cutOff($nameservers['next']);
        $current = $guest->status === 'running' ? $cutOff($nameservers['current']) : [];

        // A password change makes a new cloud-init drive under a running guest, which then looks as
        // if it had started with the new nameservers. So it counts from when it was last seen here.
        $seen = $interface->node_block_waits[$server->id] ?? null;
        $hasNotStartedSince = $guest->status === 'running' && $seen !== null
            && now()->getTimestamp() - $guest->uptimeInSeconds <= $seen;

        if ($next === [] && $current === [] && ! $hasNotStartedSince) {
            return null;
        }

        return new NodeDnsClientData($server->id, $server->uuid, $server->name, $next ?: $current, $next === []);
    }

    private function countWaitingFor(NetworkInterface $interface): int
    {
        $ids = array_keys($interface->node_block_waits ?? []);

        return $ids === [] ? 0 : $interface->servers()->whereKey($ids)->count();
    }

    /**
     * Null when SDN can't be read, which leaves its vnets as they were last seen.
     *
     * @param  list<string>  $vnets
     * @return array<string, list<string>>|null
     */
    private function vnetGateways(Node $node, array $vnets): ?array
    {
        try {
            return $this->sdn->setNode($node)->getOwnGateways($vnets);
        } catch (RequestException|ConnectionException $e) {
            Log::warning('Could not read the SDN networks on a node.', ['node_id' => $node->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** Whether $raw is the node's own interface on a VLAN the bridge's servers are on. */
    private function isVlanOf(array $raw, NetworkInterface $interface): bool
    {
        if (($raw['vlan-raw-device'] ?? null) !== $interface->name || ! is_numeric($raw['vlan-id'] ?? null)) {
            return false;
        }

        return $interface->vlans->pluck('tag')
            ->concat($interface->vlanUsage()->keys())
            ->concat($interface->addressBlockGroups->pluck('pivot.vlan_tag'))
            ->push($interface->vlan_tag)
            ->contains(fn (mixed $tag) => $tag !== null && (int) $tag === (int) $raw['vlan-id']);
    }

    /** @return list<string> */
    private function addressesOf(array $raw): array
    {
        return collect([$raw['cidr'] ?? $raw['address'] ?? null, $raw['cidr6'] ?? $raw['address6'] ?? null])
            ->filter(fn (mixed $address) => is_string($address) && $address !== '')
            ->map(fn (string $address) => strtok($address, '/'))
            ->values()
            ->all();
    }
}
