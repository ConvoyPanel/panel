<?php

namespace App\Services\Nodes;

use App\Enums\Node\NodeStatus;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Cluster\ProxmoxClusterFirewallClient;
use App\Services\Proxmox\Cluster\ProxmoxClusterStatusClient;
use App\Services\Servers\ServerFirewallService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Whether Proxmox enforces guest firewalls in a scope, and turning that on.
 *
 * A fresh Proxmox install has the datacenter firewall off, and while it is off
 * no server firewall rule, policy or address filter applies. Convoy never turns
 * it on by itself: it reconfigures every member of the cluster, so an admin
 * approves it ({@see enable()}).
 */
class ClusterFirewallService
{
    public function __construct(
        private ProxmoxClusterFirewallClient $firewallClient,
        private ProxmoxClusterStatusClient $statusClient,
        private ServerFirewallService $serverFirewall,
    ) {}

    /**
     * Reads the datacenter firewall's state through a member that answers and
     * records it. Returns what was recorded, or the last known state when no
     * member could be asked.
     */
    public function refresh(Cluster $cluster): ?bool
    {
        $node = $this->reachableNode($cluster);

        if ($node === null) {
            return $cluster->firewall_enforced;
        }

        try {
            $options = $this->firewallClient->setNode($node)->getClusterOptions();
        } catch (RequestException|ConnectionException) {
            return $cluster->firewall_enforced;
        }

        $cluster->forceFill([
            'firewall_enforced' => (bool) ($options['enable'] ?? false),
            'firewall_checked_at' => now(),
        ])->save();

        return $cluster->firewall_enforced;
    }

    /**
     * Turns the datacenter firewall on without changing what reaches anything.
     *
     * 1. A member's host firewall is on by default once the datacenter's is,
     *    and the datacenter's default inbound policy is DROP, which would cut
     *    off SSH, the web UI and Anchor. A host whose firewall nobody has
     *    configured is set off, which is how it behaves now.
     * 2. Every Convoy server in the scope without a policy gets the one its
     *    firewall page shows, ACCEPT. Proxmox's default inbound policy for a
     *    guest is DROP, so without this every such server would lose all
     *    inbound traffic.
     * 3. The datacenter firewall is turned on.
     *
     * Any failure stops before step 3, so the firewall is never turned on with
     * a member or a server left unprepared.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function enable(Cluster $cluster): void
    {
        $node = $this->reachableNode($cluster)
            ?? throw new RuntimeException('No node in this cluster can be reached.');

        $this->firewallClient->setNode($node);

        $members = $this->statusClient->setNode($node)->getStatus()->memberNames ?: [$node->name];

        foreach ($members as $member) {
            $options = $this->firewallClient->getHostOptions($member);

            if (! array_key_exists('enable', $options)) {
                $this->firewallClient->updateHostOptions($member, ['enable' => 0]);
            }
        }

        $this->servers($cluster)->each(function (Server $server): void {
            try {
                $this->serverFirewall->seedDefaultPolicies($server);
            } catch (RequestException $e) {
                // A server whose guest hasn't been built yet has no firewall to
                // prepare, and gets its policies when it is.
                if (! str_contains($e->getMessage(), 'does not exist')) {
                    throw $e;
                }
            }
        });

        $this->firewallClient->updateClusterOptions(['enable' => 1]);

        $cluster->forceFill([
            'firewall_enforced' => true,
            'firewall_checked_at' => now(),
            'firewall_enabling_at' => null,
            'firewall_error' => null,
        ])->save();
    }

    /**
     * A member that answered the last poll and carries Proxmox calls.
     */
    private function reachableNode(Cluster $cluster): ?Node
    {
        return $cluster->nodes()
            ->get()
            ->first(fn (Node $node) => $node->currentStatus() === NodeStatus::ONLINE && $node->proxiesProxmox());
    }

    /**
     * @return Collection<int, Server>
     */
    private function servers(Cluster $cluster)
    {
        return Server::query()
            ->whereIn('node_id', $cluster->nodes()->select('id'))
            ->whereNotNull('vmid')
            ->with('node')
            ->get();
    }
}
