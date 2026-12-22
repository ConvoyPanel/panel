<?php

namespace App\Enums\Server;

/**
 * Whose guest is at a server's VMID when Proxmox says there already is one.
 */
enum VmidOwner
{
    case THIS_SERVER;
    case ANOTHER_GUEST;

    /** Proxmox couldn't be asked, or the guest shares the server's name but not its identity. */
    case UNKNOWN;
}
