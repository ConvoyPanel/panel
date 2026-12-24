<?php

namespace App\Enums\Node\Network;

/** Whether the servers on a bridge can reach the node itself: SSH, Proxmox, Anchor and its tailnet. */
enum NodeAccess: string
{
    /** The node has no address on the bridge, or its own internet connection is on it. */
    case NONE = 'none';
    case OPEN = 'open';
    /** Open until no server on it uses the node for DNS. */
    case WAITING = 'waiting';
    /** Sent to Anchor, which hasn't confirmed it yet. */
    case BLOCKING = 'blocking';
    case BLOCKED = 'blocked';
    /** Anchor couldn't do it. */
    case FAILED = 'failed';
}
