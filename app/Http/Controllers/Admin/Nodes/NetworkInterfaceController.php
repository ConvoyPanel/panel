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
use App\Services\Nodes\NatNetworkService;
use App\Services\Proxmox\Node\ProxmoxNetworkClient;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Spatie\LaravelData\DataCollection;

class NetworkInterfaceController
{
    public function __construct(
        private ProxmoxNetworkClient $client,
        private NatNetworkService $natNetworks,
    ) {}

    public function index(Node $node)
    {
        $interfaces = $node->networkInterfaces()
            ->withCount(['servers', 'addressBlockGroups'])
            ->with('vlans')
            ->get();

        return NetworkInterfaceData::collect(
            $this->withVlanUsage($interfaces),
            DataCollection::class,
        );
    }

    /**
     * The bridges the node itself reports, for picking one to add and for
     * flagging a saved interface the node no longer has.
     */
    public function fetchFromProxmox(Node $node)
    {
        return NodeBridgeData::collect(
            $this->client->setNode($node)->getBridges(),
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
        $data = $request->validated();
        if (($data['is_vlan_aware'] ?? false) === false) {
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
        $data = $request->validated();
        if (($data['is_vlan_aware'] ?? $networkInterface->is_vlan_aware) === false) {
            $data['vlan_tag'] = null;
        }

        $networkInterface->update($data);

        if ($networkInterface->wasChanged(['name', 'port_forward_start', 'port_forward_end'])) {
            dispatch(new SyncPortForwardsJob($node->id));
        }

        if ($networkInterface->wasChanged(['name', 'is_vlan_aware', 'vlan_tag'])) {
            if (! $networkInterface->is_vlan_aware) {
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
                ->load('vlans'),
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
