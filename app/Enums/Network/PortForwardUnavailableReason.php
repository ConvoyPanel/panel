<?php

namespace App\Enums\Network;

enum PortForwardUnavailableReason: string
{
    /** The server's bridge doesn't have port forwarding on. */
    case NOT_ENABLED = 'not-enabled';
    /** The node has no agent that can apply forwards. */
    case NO_AGENT = 'no-agent';
    /** The server has no IPv4 address to forward to. */
    case NO_ADDRESS = 'no-address';
}
