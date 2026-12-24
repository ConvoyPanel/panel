<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\Network\NodeBridgeData;
use App\Data\Node\NetworkInterfaceData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Admin\Nodes\DeleteNetworkInterfaceRequest;
use App\Http\Requests\Admin\Nodes\NetworkInterfaces\NatNetworkRequest;
use App\Http\Requests\Admin\Nodes\NetworkInterfaces\NetworkInterfaceRequest;
use App\Jobs\Node\SyncPortForwardsJob;
use App\Jobs\Server\SyncNetworkSettingsJob;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\BridgeSyncService;
use App\Services\Nodes\NatNetworkService;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Spatie\LaravelData\DataCollection;

class NetworkInterfaceController
{
    public function __construct(
        private BridgeSyncService $bridges,
        private ProxmoxNetworkClient $network,
        private NatNetworkService $natNetworks,
    ) {}

    public function index(Node $node)
    {
        $interfaces = $node->networkInterfaces()
            ->withCount(['servers', 'addressBlockGroups'])
            ->with(['vlans', 'addressBlockGroups.addressBlocks'])
            // The order placement considers them in.
            ->orderBy('id')
            ->get();

        return NetworkInterfaceData::collect(
            $this->withVlanUsage($interfaces),
            DataCollection::class,
        );
    }

    /**
     * The bridges the node itself reports, for picking one to add and for
     * flagging a saved interface the node no longer has. Reading them also
     * brings each saved interface's VLAN settings up to date, so the client
     * refetches the list when an answer here disagrees with it.
     */
    public function fetchFromProxmox(Node $node)
    {
        return NodeBridgeData::collect(
            $this->bridges->sync($node),
            DataCollection::class,
        );
    }

    /**
     * Resolve VLAN usage for the whole list in one query. Without this each
     * interface would ask for its own counts while the data object is being
     * built — the list is short, but the query count would track it.
     *
     * @param  Collection<int, NetworkInterface>  $interfaces
     * @return Collection<int, NetworkInterface>
     */
    private function withVlanUsage(Collection $interfaces): Collection
    {
        $usage = NetworkInterface::vlanUsageFor($interfaces);

        return $interfaces->each(function (NetworkInterface $interface) use ($usage) {
            $interface->resolvedVlanUsage = $usage->get($interface->id) ?? collect();
        });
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

        return $this->respondWith($interface);
    }

    /**
     * What to know before creating a NAT network: applying it makes Proxmox
     * reload the node's network, which runs its interfaces' commands again.
     */
    public function natWarnings(Node $node)
    {
        return ['data' => ['rerunsCommands' => $this->network->setNode($node)->hasInterfaceCommands()]];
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
        );

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_CREATED,
            subject: $node,
            properties: ['name' => $interface->name, 'nat' => $subnet->toString()],
        );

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

        $networkInterface->update($data);

        if ($networkInterface->wasChanged(['name', 'port_forward_start', 'port_forward_end'])) {
            dispatch(new SyncPortForwardsJob($node->id));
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
                'changed' => $networkInterface->getChangedAttributeNames(),
            ],
        );

        return $this->respondWith($networkInterface);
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

        return NetworkInterfaceData::from(
            $interface
                ->loadCount(['servers', 'addressBlockGroups'])
                ->load(['vlans', 'addressBlockGroups.addressBlocks']),
        );
    }

    public function destroy(DeleteNetworkInterfaceRequest $request, Node $node, NetworkInterface $networkInterface): Response
    {
        $name = $networkInterface->name;
        $forwardedPorts = $networkInterface->forwardsPorts();

        if ($networkInterface->isManagedNat()) {
            $this->natNetworks->delete($networkInterface);
        } else {
            $networkInterface->delete();
        }

        if ($forwardedPorts) {
            dispatch(new SyncPortForwardsJob($node->id));
        }

        Audit::record(
            AuditEvent::ADMIN_NODE_INTERFACE_DELETED,
            subject: $node,
            properties: ['name' => $name],
        );

        return response()->noContent();
    }
}
