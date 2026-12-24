<?php

namespace App\Enums\Server;

/**
 * What importing a guest would mean for one address it uses, judged against the
 * pools attached to the guest's bridge.
 *
 * Three verdicts claim the address as they stand. Every other one needs the
 * admin to fix the address model first (add a block, attach a pool, unreserve,
 * release) or to remove the address from the guest. Nothing is left unmanaged:
 * an imported server holds every address it uses.
 */
enum AddressImportVerdict: string
{
    /** A free row in exactly one block on the guest's bridge, or one of the server that lost the guest. */
    case Claim = 'claim';

    /** In exactly one block on the guest's bridge, with no row yet. One is written. */
    case Mint = 'mint';

    /** Already held by this server. Only on a re-run. */
    case AlreadyHeld = 'already_held';

    /** Assigned to another server. */
    case Conflict = 'conflict';

    /** The network, broadcast or gateway address of its block. Can only be removed. */
    case SystemReserved = 'system_reserved';

    /** Held out of the pool by an admin. */
    case AdminReserved = 'admin_reserved';

    /** In a block whose pool isn't attached to the guest's bridge. */
    case Unreachable = 'unreachable';

    /** In two or more blocks on the guest's bridge. The admin picks one. */
    case Ambiguous = 'ambiguous';

    /** Not in any block Convoy has. */
    case Outside = 'outside';

    public function claimsTheAddress(): bool
    {
        return $this === self::Claim || $this === self::Mint || $this === self::AlreadyHeld;
    }
}
