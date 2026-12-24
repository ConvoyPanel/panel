<?php

namespace App\Enums\Server;

/** Why Proxmox didn't start a server again when its node restarted. */
enum MissedStartCause: string
{
    case STORAGE_OFFLINE = 'storage_offline';

    /** Proxmox tried, and said why it couldn't. */
    case START_FAILED = 'start_failed';

    /** Proxmox leaves it off on purpose: "Start on boot" isn't on for it. */
    case START_ON_BOOT_OFF = 'start_on_boot_off';

    /** Nothing on the node says why. */
    case UNKNOWN = 'unknown';
}
