<?php

namespace App\Enums\Server;

/**
 * Whose guest is at a server's VMID.
 */
enum VmidOwner
{
    case THIS_SERVER;
    case ANOTHER_GUEST;

    /** The node has no VM with that VMID. */
    case NO_GUEST;

    /** The guest has something in common with the server, but its UUID doesn't settle it. */
    case UNKNOWN;
}
