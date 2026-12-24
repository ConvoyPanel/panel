<?php

namespace App\Enums\Server;

/** What keeps a node from taking a new server, in the order it's looked for. */
enum PlacementProblem: string
{
    /** No KVM storage left to placement has room for the disk. */
    case NO_STORAGE = 'no_storage';

    /** No bridge is left to placement, or none carries the VLAN asked for. */
    case NO_NETWORK = 'no_network';

    /** No network on the node has the addresses the server needs. */
    case NO_ADDRESSES = 'no_addresses';

    /** Only VLANs have the addresses, and more than one does. */
    case NETWORK_NOT_CHOSEN = 'network_not_chosen';
}
