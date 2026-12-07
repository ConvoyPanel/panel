<?php

namespace App\Enums\Server;

/** What the admin chose for one address of a guest being imported. */
enum AddressImportDecision: string
{
    /** The server holds it. For an ambiguous address, in the block the admin picked. */
    case Claim = 'claim';

    /** Taken off the guest: Convoy rewrites its ipconfig0 without it. */
    case Remove = 'remove';
}
