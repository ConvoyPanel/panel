<?php

namespace App\Enums\Server;

/** How far along the mount of an ISO is. */
enum MediaMountState: string
{
    /** The server's node is still downloading it. It's mounted when that is done. */
    case COPYING = 'copying';

    /** The node couldn't download it, or Proxmox refused the mount after that. */
    case FAILED = 'failed';

    /** In a drive the running server doesn't have yet. It gets it when it's restarted from the panel. */
    case AT_RESTART = 'at_restart';

    case MOUNTED = 'mounted';
}
