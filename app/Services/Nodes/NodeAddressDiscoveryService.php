<?php

namespace App\Services\Nodes;

use App\Data\Node\Testing\ConnectionResultData;
use App\Enums\Node\ConnectionErrorCode;
use App\Models\Node;

/**
 * Finds which address reaches a node that enrolled itself.
 *
 * Enrollment leaves the node with the addresses worth trying, because the
 * agent only starts serving afterwards. Once it is up, each is tried through
 * the agent the way every Proxmox call goes, first with the system's trust
 * store (a public certificate) and then with the cluster CA (Proxmox's
 * default). The first that answers is kept.
 */
class NodeAddressDiscoveryService
{
    public function __construct(private NodeConnectionTestService $connections) {}

    /**
     * Returns null once the node has its address, or the first failure when
     * no candidate answered. The candidates stay for the next try.
     */
    public function discover(Node $node): ?ConnectionResultData
    {
        $ca = $node->tls_ca;
        $first = null;

        foreach ($node->address_candidates ?? [] as $fqdn) {
            foreach (array_values(array_unique([null, $ca])) as $trust) {
                $probe = $node->replicate();
                $probe->forceFill(['fqdn' => $fqdn, 'tls_ca' => $trust]);

                $result = $this->connections->handle($probe);

                if ($result->success) {
                    $node->forceFill([
                        'fqdn' => $fqdn,
                        'tls_ca' => $trust,
                        'address_candidates' => null,
                    ])->save();

                    return null;
                }

                $first ??= $result;

                // Only a certificate failure is worth retrying with the CA.
                if ($result->errorCode !== ConnectionErrorCode::TLS_ERROR) {
                    break;
                }
            }
        }

        return $first;
    }
}
