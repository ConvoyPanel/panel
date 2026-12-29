<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ServerResourceData;
use App\Data\Node\Network\NodeAccessData;
use App\Data\Node\Network\NodeDnsClientData;
use App\Enums\Node\Network\NodeAccess;
use App\Enums\Server\PendingChange;
use App\Enums\Server\PowerState;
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
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\CloudinitService;
use App\Services\Servers\GuestUptimeService;
use App\Services\Servers\PendingRestartService;
use App\Services\Servers\ServerNetworkService;
use Carbon\CarbonImmutable;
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
        private ProxmoxServerClient $serverClient,
        private PendingRestartService $pendingRestart,
        private GuestUptimeService $guestUptime,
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
            ->reject(fn (NetworkInterface $interface): bool => $interface->isManagedNat())
            ->pluck('name')
            ->diff($listed->pluck('iface'));
        $gateways = $vnets->isEmpty() ? [] : $this->vnetGateways($node, $vnets->values()->all());

        // Where an address without a gateway is, the node is on the servers' network. The interface
        // with the gateway is its way out, which every machine there can reach it by anyway.
        $routed = $listed->filter(fn (array $raw): bool => $this->addressesOf($raw) !== []
            && blank($raw['gateway'] ?? null)
            && blank($raw['gateway6'] ?? null));

        foreach ($interfaces as $interface) {
            $interface->node_interfaces = match (true) {
                $interface->isManagedNat(), ($gateways[$interface->name] ?? []) !== [] => [$interface->name],
                $gateways === null && $vnets->contains($interface->name) => $interface->node_interfaces,
                default => $routed
                    ->filter(fn (array $raw): bool => $raw['iface'] === $interface->name || $this->isVlanOf($raw, $interface))
                    ->pluck('iface')
                    ->values()
                    ->all(),
            };

            if ($interface->isDirty('node_interfaces')) {
                $interface->save();
            }
        }

        $node->network_addresses = $listed
            ->flatMap(fn (array $raw): array => $this->addressesOf($raw))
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
                ->first(fn (array $exposed): bool => in_array($exposed['bridge'], $names, true))['rule'] ?? null;
            $isReachable = $interface->isManagedNat() || $rule !== null || ($interface->node_interfaces ?? []) !== [];

            $error = collect($report['refused'] ?? [])
                ->first(fn (array $refused): bool => in_array($refused['bridge'], $names, true))['reason']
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
     * @param  bool  $asksGuests  Notice a restart from inside a guest too. A guest that doesn't
     *                            answer takes seconds, so not while someone waits for the list.
     * @return Collection<int, NodeDnsClientData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function dnsClients(NetworkInterface $interface, bool $asksGuests = false): Collection
    {
        /** @var Node $node */
        $node = $interface->node;
        $servers = $interface->servers()->orderBy('name')->get()->filter(fn (Server $server): bool => $server->hasGuest());

        if ($servers->isEmpty()) {
            return collect();
        }

        $guests = $this->resources->setNode($node)->getResources()->keyBy('vmid');
        $own = $this->network->setNode($node)->getDnsServers();

        return $servers
            ->map(fn (Server $server): ?NodeDnsClientData => $guests->has($server->vmid)
                ? $this->dnsClient($interface, $server->setRelation('node', $node), $guests->get($server->vmid), $own, $asksGuests)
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
            // One that waits already goes on with the servers it knows of.
            'node_block_waits' => $replaceNameservers ? $interface->node_block_waits : null,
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
        $readAt = now()->getTimestamp();
        $clients = $this->dnsClients($interface);
        // First of all: Proxmox knows only the new nameservers once they are changed.
        $this->waitFor($interface, $clients, $readAt);
        $clients = $clients->reject(fn (NodeDnsClientData $client): bool => $client->isRestartPending);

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
     * Start the blocks that wait, where no server uses the node for DNS anymore. The servers are
     * looked at on a node whose Anchor can't block yet as well, so that it's known what they ran
     * with when it can.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function settle(Node $node): void
    {
        foreach ($node->networkInterfaces()->where('is_node_block_waiting', true)->get() as $interface) {
            $readAt = now()->getTimestamp();
            $clients = $this->dnsClients($interface->setRelation('node', $node), asksGuests: true);

            if ($clients->isEmpty() && $node->anchorCan(GuestNetworkSettings::CAPABILITY)) {
                $interface->update(['is_node_blocked' => true, 'is_node_block_waiting' => false, 'node_block_waits' => null]);
            } else {
                $this->waitFor($interface, $clients, $readAt);
            }
        }
    }

    /**
     * Keeps when each server was last seen to use the node for DNS. It has to start once more
     * from then on.
     *
     * @param  Collection<int, NodeDnsClientData>  $clients
     */
    private function waitFor(NetworkInterface $interface, Collection $clients, int $readAt): void
    {
        $seen = $interface->node_block_waits ?? [];

        $interface->update(['node_block_waits' => $clients->mapWithKeys(fn (NodeDnsClientData $client): array => [
            $client->id => match (true) {
                $client->isRestartPending => $seen[$client->id] ?? $readAt,
                $client->nameservers !== [] => $readAt,
                // It couldn't be read, which is no reason to ask for another restart.
                default => $seen[$client->id] ?? 0,
            },
        ])->all()]);
    }

    /** Whether the node's Anchor has yet to say that it took up what the panel sends now. */
    public function isUnconfirmed(Node $node): bool
    {
        $settings = $this->settings->for($node);

        return $settings !== null && ($node->agent_guest_networks['revision'] ?? null) !== $settings['revision'];
    }

    /** @param  list<string>  $own  The node's own nameservers. */
    private function dnsClient(NetworkInterface $interface, Server $server, ServerResourceData $guest, array $own, bool $asksGuest): ?NodeDnsClientData
    {
        /** @var Node $node */
        $node = $server->node;
        $cutOff = fn (?array $list): array => array_values(array_filter(
            $list ?? $own,
            fn (string $nameserver): bool => $this->nameservers->isCutOff($node, $nameserver),
        ));

        // Proxmox only says what the cloud-init drive has. Convoy makes that again with every
        // change, under a guest that goes on with what it started with. So what counts is whether
        // the server has started since it was changed, or since it was last seen here.
        $change = $this->pendingRestart->find($server, PendingChange::NAMESERVERS);
        $before = $change === null ? [] : $cutOff($change['from'] ?: null);
        $since = max(
            $interface->node_block_waits[$server->id] ?? 0,
            $before === [] ? 0 : CarbonImmutable::parse($change['changed_at'])->getTimestamp(),
        );

        try {
            $nameservers = $this->cloudinit->setServer($server)->getNameservers();
            $next = $cutOff($nameservers['next']);
            $current = $guest->status === 'running' ? $cutOff($nameservers['current']) : [];

            if ($next === [] && $current === [] && ($since === 0 || $this->hasStartedSince($server, $since, $asksGuest))) {
                return null;
            }
        } catch (Throwable $e) {
            Log::warning('Could not read a server\'s nameservers.', ['server_id' => $server->id, 'error' => $e->getMessage()]);

            // As good as one that does: the block takes its DNS away if it is one.
            return new NodeDnsClientData($server->id, $server->uuid, $server->name, [], false);
        }

        return new NodeDnsClientData($server->id, $server->uuid, $server->name, $next ?: $before ?: $current, $next === []);
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function hasStartedSince(Server $server, int $since, bool $asksGuest): bool
    {
        // Not from the list of guests, which is up to some seconds old.
        $state = $this->serverClient->setServer($server)->getState();

        if ($state->powerState === PowerState::STOPPED || now()->getTimestamp() - $state->uptime > $since) {
            return true;
        }

        // The VM keeps running when the guest restarts itself.
        $uptime = $asksGuest ? $this->guestUptime->seconds($server) : null;

        return $uptime !== null && now()->getTimestamp() - $uptime > $since;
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
            ->contains(fn (mixed $tag): bool => $tag !== null && (int) $tag === (int) $raw['vlan-id']);
    }

    /** @return list<string> */
    private function addressesOf(array $raw): array
    {
        return collect([$raw['cidr'] ?? $raw['address'] ?? null, $raw['cidr6'] ?? $raw['address6'] ?? null])
            ->filter(fn (mixed $address): bool => is_string($address) && $address !== '')
            ->map(fn (string $address): string|false => strtok($address, '/'))
            ->values()
            ->all();
    }
}
