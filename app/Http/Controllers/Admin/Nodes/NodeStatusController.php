<?php

namespace App\Http\Controllers\Admin\Nodes;

use App\Data\Node\Status\NodeStatusData;
use App\Enums\Node\ConnectionErrorCode;
use App\Enums\Node\NodeStatus;
use App\Exceptions\Http\Node\NodeUnreachableException;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Jobs\Node\PollNodeStatusJob;
use App\Models\Node;
use App\Services\Nodes\NodeReachability;
use App\Services\Proxmox\Node\ProxmoxStatusClient;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;

class NodeStatusController
{
    /**
     * `check` asks a node that is known to be down all the same, for an admin
     * who has just fixed it.
     *
     * @throws NodeUnreachableException
     */
    public function __invoke(Request $request, Node $node, ProxmoxStatusClient $client, NodeReachability $reachability): NodeStatusData
    {
        $ask = fn (): NodeStatusData => $client->setNode($node)->getStatus();

        try {
            if (! $request->boolean('check')) {
                return $ask();
            }

            $status = $reachability->probe($ask);

            // It's back: the recorded status follows now, not at the next poll.
            if ($node->status !== NodeStatus::ONLINE) {
                PollNodeStatusJob::dispatch($node->id);
            }

            return $status;
        } catch (ConvoyRequestException|GuzzleRequestException|ConnectionException $e) {
            // Letting this escape produced an anonymous 500, so the overview could
            // only say "live status is unavailable" -- true, useless, and the same
            // sentence whether the certificate was untrusted or the token was
            // wrong. Classify it the way the connection test already does and the
            // UI can name the cause and the fix.
            throw new NodeUnreachableException(
                ConnectionErrorCode::fromException($e),
                previous: $e,
            );
        }
    }
}
