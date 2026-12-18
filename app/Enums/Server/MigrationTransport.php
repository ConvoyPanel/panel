<?php

namespace App\Enums\Server;

/**
 * How a guest actually gets from one node to the other.
 *
 * Where the two nodes sit decides what is possible: `qm migrate` only reaches
 * members of the source's cluster, and Anchor reaches any node that runs a
 * capable one. Between members both are offered and the operator picks,
 * because the two cost very different things.
 */
enum MigrationTransport: string
{
    /**
     * `qm migrate` between members of one PVE cluster. Live when the addresses
     * follow, and the only transport that can keep a guest running.
     */
    case Cluster = 'cluster';

    /**
     * `vzdump` on the source, a direct node-to-node download, and `qmrestore`
     * on the destination, driven over Anchor. Offline for the whole transfer:
     * there is no supported live migration between separate clusters, and the
     * two candidates are refused for the reasons recorded in
     * docs/migration-anchor-contract.md. Between members of one cluster it is
     * the way around a `qm migrate` that Proxmox refuses, and the copy gets a
     * new VMID because the source still holds the old one.
     */
    case Anchor = 'anchor';
}
