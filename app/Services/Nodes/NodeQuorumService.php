<?php

namespace App\Services\Nodes;

use App\Data\Cluster\ClusterStatusData;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Models\Node;
use App\Services\Proxmox\Cluster\ProxmoxClusterStatusClient;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\ConnectionException;

/**
 * Whether a node's side of its cluster has quorum.
 *
 * Without it Proxmox still shuts guests down, but refuses to start or create any, and a restart
 * ends "OK" with the guest off. So whatever stops a guest to start it again asks here first.
 */
class NodeQuorumService
{
    public function __construct(private ProxmoxClusterStatusClient $clusterStatus) {}

    /** Keeps what a poll of the node just learned. */
    public function record(Node $node, ClusterStatusData $status): void
    {
        if ($node->has_quorum !== $status->isQuorate) {
            $node->forceFill(['has_quorum' => $status->isQuorate])->save();
        }
    }

    /**
     * Asks the node, because the last poll can be a minute old. When it doesn't answer, the poll's
     * reading counts. A node outside a cluster always has it.
     */
    public function isMissing(Node $node): bool
    {
        if ($node->cluster === null || $node->cluster->isStandalone()) {
            return false;
        }

        try {
            $this->record($node, $this->clusterStatus->setNode($node)->getStatus());
        } catch (ConvoyRequestException|GuzzleRequestException|ConnectionException) {
            // The request that follows says better what is wrong with the node.
        }

        return $node->has_quorum === false;
    }

    /**
     * @throws NoQuorumException
     */
    public function assertPresent(Node $node): void
    {
        if ($this->isMissing($node)) {
            throw new NoQuorumException;
        }
    }
}
