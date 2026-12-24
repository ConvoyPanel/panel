<?php

namespace App\Enums\Server;

/** What one of a server's addresses is, in a list of all of them. */
enum ConnectAddressKind: string
{
    case PUBLIC = 'public';
    /** Reached from its own network only. */
    case PRIVATE = 'private';
    /** An address and a port that lead to one of the server's ports. */
    case FORWARD = 'forward';
}
