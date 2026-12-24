<?php

namespace App\Enums\Server;

/** What a search found a server by, when it isn't its name. */
enum ServerSearchField: string
{
    case HOSTNAME = 'hostname';
    case ADDRESS = 'address';
    case VMID = 'vmid';
    case OWNER = 'owner';
    case UUID = 'uuid';
}
