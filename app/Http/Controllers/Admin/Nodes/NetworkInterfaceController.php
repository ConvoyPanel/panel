<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\Network\NodeBridgeData;
use App\Data\Node\Network\NodeDnsClientData;
use App\Data\Node\NetworkInterfaceData;
use App\Enums\Audit\AuditEvent;
use App\Exceptions\Http\RefusedException;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\DeleteNetworkInterfaceRequest;
use App\Http\Requests\Admin\Nodes\NetworkInterfaces\NatNetworkRequest;
use App\Http\Requests\Admin\Nodes\NetworkInterfaces\NetworkInterfaceRequest;
use App\Http\Requests\Admin\Nodes\NetworkInterfaces\UpdateNodeAccessRequest;
use App\Jobs\Node\ReconcileNodeAccessJob;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\BridgeSyncService;
use App\Services\Nodes\NatNetworkService;
use App\Services\Nodes\NodeAccessService;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Spatie\LaravelData\DataCollection;
use Throwable;

class NetworkInterfaceController
{
    public function __construct(
        private BridgeSyncService $bridges,
        private ProxmoxNetworkClient $network,
        private NatNetworkService $natNetworks,
        private NodeAccessService $access,
    ) {}

    public function index(Node $node)
    {
        $interfaces = $node->networkInterfaces()
            ->withCount(['servers', 'addressBlockGroups'])
            ->with(['vlans', 'addressBlockGroups.addressBlocks'])
            // The order placement considers them in.
            ->orderBy('id')
            ->get();

        NetworkInterface::loadVlanUsage($interfaces);
        $this->access->describe($node, $interfaces);

        return NetworkInterfaceData::collect($interfaces, DataCollection::class);
    }

    /**
     * The bridges the node itself reports, for picking one to add and for
     * flagging a saved interface the node no longer has. Reading them also
     * brings each saved interface's VLAN settings up to date, and what its
     * servers can reach on the node, so the client refetches the list.
     */
    public function fetchFromProxmox(Node $node)
    {
        $bridges = $this->bridges->sync($node);
        $this->refreshAccess($node);

        return NodeBridgeData::collect($bridges, DataCollection::class);
    }

    public function store(NetworkInterfaceRequest $request, Node $node)
    {
        $data = $request->interfaceAttributes();
        if (! $data['is_vlan_aware']) {
            $data['vlan_tag'] = null;
        }

        $interface = $node->networkInterfaces()->create($data);

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_CREATED,
            subject: $node,
            properties: ['name' => $interface->name, 'is_vlan_aware' => $interface->is_vlan_aware],
        );

        $this->refreshAccess($node);
        ReconcileNodeAccessJob::dispatch($node->id);

        return $this->respondWith($interface->refresh());
    }

    /**
     * What to know before creating a NAT network: applying it makes Proxmox
     * reload the node's network, which runs its interfaces' commands again.
     */
    public function natWarnings(Node $node)
    {
        return ['data' => ['reruns_commands' => $this->network->setNode($node)->hasInterfaceCommands()]];
    }

    /**
     * Creates a private network on the node as a Proxmox SDN Simple zone with
     * SNAT, and an address pool for it.
     */
    public function storeNat(NatNetworkRequest $request, Node $node)
    {
        $subnet = $request->subnet();

        $interface = $this->natNetworks->create(
            $node,
            $request->string('name')->toString(),
            $subnet,
            $request->input('description'),
            $request->safe()->only([
                'port_forward_start',
                'port_forward_end',
                'port_forward_limit',
                'public_address',
            ]),
            $request->boolean('is_isolated', true),
        );

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_CREATED,
            subject: $node,
            properties: ['name' => $interface->name, 'nat' => $subnet->toString()],
        );

        ReconcileNodeAccessJob::dispatch($node->id);

        return $this->respondWith($interface);
    }

    public function update(NetworkInterfaceRequest $request, Node $node, NetworkInterface $networkInterface)
    {
        $data = $request->interfaceAttributes();
        $isSynced = $request->isSyncedFromProxmox();
        if (! $data['is_vlan_aware']) {
            // A default tag left from before Proxmox stopped reporting the
            // bridge as VLAN-aware stays until the admin sorts the servers on
            // it out. The form has no tag field for such a bridge, so a save
            // there would otherwise clear it unasked.
            if ($isSynced) {
                unset($data['vlan_tag']);
            } else {
                $data['vlan_tag'] = null;
            }
        }

        // First, because Proxmox can refuse it.
        $isIsolated = $request->boolean('is_isolated', $networkInterface->is_isolated);
        $changesIsolation = $networkInterface->isManagedNat() && $isIsolated !== $networkInterface->is_isolated;
        if ($changesIsolation) {
            $this->natNetworks->setIsolation($networkInterface, $isIsolated);
        }

        $networkInterface->update($data);

        if ($networkInterface->wasChanged(['name', 'port_forward_start', 'port_forward_end'])) {
            dispatch(new SyncPortForwardsJob($node->id));
        }

        if ($changesIsolation || $networkInterface->wasChanged('name')) {
            ReconcileNodeAccessJob::dispatch($node->id);
        }

        // A change Proxmox reported is left alone, the same as a sync leaves
        // it: no tags cleared and no guest NICs rewritten. Only an admin
        // switching VLAN-aware on a bridge Proxmox doesn't list acts on it.
        $isAwareChangedHere = ! $isSynced && $networkInterface->wasChanged('is_vlan_aware');

        if ($networkInterface->wasChanged(['name', 'vlan_tag']) || $isAwareChangedHere) {
            if ($isAwareChangedHere && ! $networkInterface->is_vlan_aware) {
                Server::query()
                    ->where('network_interface_id', $networkInterface->id)
                    ->update(['vlan_tag' => null]);

                // A VLAN on a bridge that no longer trunks is unreachable: the
                // sync forces a null tag on every server here, so nothing can
                // resolve to it. Drop the declarations alongside the server
                // tags this already clears, rather than leave a tree of VLANs
                // that can never have a member.
                $networkInterface->vlans()->delete();
            }

            Server::query()
                ->where('network_interface_id', $networkInterface->id)
                ->each(fn (Server $server) => dispatch(new SyncNetworkSettingsJob($server)));
        }

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_UPDATED,
            subject: $node,
            properties: [
                'name' => $networkInterface->name,
                'changed' => array_values(array_unique([
                    ...$networkInterface->getChangedAttributeNames(),
                    ...($changesIsolation ? ['is_isolated'] : []),
                ])),
            ],
        );

        return $this->respondWith($networkInterface);
    }

    /** The servers on a bridge that would lose their DNS if they were kept off the node. */
    public function dnsClients(Node $node, NetworkInterface $networkInterface)
    {
        return NodeDnsClientData::collect(
            $this->access->dnsClients($networkInterface->setRelation('node', $node)),
            DataCollection::class,
        );
    }

    public function updateAccess(UpdateNodeAccessRequest $request, Node $node, NetworkInterface $networkInterface)
    {
        $networkInterface->setRelation('node', $node);

        if ($request->boolean('is_blocked')) {
            $this->access->block(
                $networkInterface,
                array_values($request->validated('allowed_addresses') ?? []),
                $request->boolean('replace_nameservers'),
            );
        } else {
            $this->access->allow($networkInterface);
        }

        Audit::record(
            $request->boolean('is_blocked')
                ? AuditEvent::ADMIN_NODE_ACCESS_BLOCKED
                : AuditEvent::ADMIN_NODE_ACCESS_ALLOWED,
            subject: $node,
            properties: [
                'name' => $networkInterface->name,
                ...($request->boolean('is_blocked') ? ['allowed_addresses' => $networkInterface->node_access_allowed ?? []] : []),
            ],
        );

        return $this->respondWith($networkInterface->refresh());
    }

    /** Best effort: the list goes on with what was last seen. */
    private function refreshAccess(Node $node): void
    {
        try {
            $this->access->refresh($node);
        } catch (Throwable $e) {
            Log::warning('Could not read what a node\'s servers can reach on it.', [
                'node_id' => $node->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The client merges a write response straight into its cached list, so
     * every write path has to carry the same derived fields the list does —
     * otherwise editing an interface would blank the servers, pools and VLANs
     * already on it until the next refetch.
     */
    private function respondWith(NetworkInterface $interface): NetworkInterfaceData
    {
        $interface->resolvedVlanUsage = null;
        /** @var Node $node */
        $node = $interface->node;
        $this->access->describe($node->refresh(), [$interface]);

        return NetworkInterfaceData::from(
            $interface
                ->loadCount(['servers', 'addressBlockGroups'])
                ->load(['vlans', 'addressBlockGroups.addressBlocks']),
        );
    }

    public function destroy(DeleteNetworkInterfaceRequest $request, Node $node, NetworkInterface $networkInterface): Response
    {
        $isInUse = $networkInterface->addressBlockGroups()
            ->whereHas('addressBlocks.addresses.server', fn (Builder $query) => $query->where('node_id', $node->id))
            ->exists();

        if ($isInUse) {
            throw RefusedException::conflict(
                'network_interface_in_use',
                __('This network interface cannot be deleted because it is in use by one or more servers.'),
            );
        }

        $name = $networkInterface->name;
        $forwardedPorts = $networkInterface->forwardsPorts();
        $isNodeBlocked = $networkInterface->is_node_blocked;

        if ($networkInterface->isManagedNat()) {
            $this->natNetworks->delete($networkInterface);
        } else {
            $networkInterface->delete();
        }

        if ($forwardedPorts) {
            dispatch(new SyncPortForwardsJob($node->id));
        }

        if ($isNodeBlocked) {
            ReconcileNodeAccessJob::dispatch($node->id);
        }

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_DELETED,
            subject: $node,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }
}
