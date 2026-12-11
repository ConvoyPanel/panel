<?php

namespace App\Enums\Server;

/**
 * Where a VMID has to be unique. Proxmox numbers guests across a whole
 * cluster, so a clustered node shares its VMIDs with the other members, and a
 * standalone node has its own.
 */
enum VmidScopeType: string
{
    case CLUSTER = 'cluster';
    case NODE = 'node';
}
