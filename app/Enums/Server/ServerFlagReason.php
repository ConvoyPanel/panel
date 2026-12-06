<?php

namespace App\Enums\Server;

/**
 * Why a server is flagged for a human. Stored as this key with a properties
 * bag beside it (`servers.flag_properties`), never as a sentence: the wording
 * lives on the frontend, so it can be reworded or translated without a
 * migration. Same split as the audit log.
 *
 * Every placement reason is re-checked on each poll and cleared once it no
 * longer holds (see ServerPlacementService).
 */
enum ServerFlagReason: string
{
    /** More than one server holds the VMID reported on another node. Properties: `vmid`, `node`. */
    case DUPLICATE_VMID = 'duplicate_vmid';

    /** Proxmox moved the guest to a member Convoy has not registered. Properties: `vmid`, `node`. */
    case UNREGISTERED_NODE = 'unregistered_node';

    /** The guest on the new node carries a different SMBIOS UUID. Properties: `vmid`, `node`. */
    case IDENTITY_MISMATCH = 'identity_mismatch';

    /** Re-homed onto a node with no bridge of the same name. Properties: `node`, `bridge`. */
    case MISSING_BRIDGE = 'missing_bridge';

    /** Re-homed onto a bridge that does not carry the server's pools. Properties: `node`, `bridge`, `pools`. */
    case UNREACHABLE_ADDRESSES = 'unreachable_addresses';

    /**
     * Adopted with addresses the panel could not claim. Properties: `node`,
     * `addresses` (each `ip` and `verdict`). Cleared once the server holds
     * every one of them, or by an operator who leaves them unmanaged.
     */
    case UNCLAIMED_ADDRESSES = 'unclaimed_addresses';

    /**
     * Whether this reason is about where the guest runs. These clear only
     * when the poll sees the condition resolved, never by hand: clearing one
     * by hand would only last until the next poll raised it again.
     */
    public function isPlacement(): bool
    {
        return $this !== self::UNCLAIMED_ADDRESSES;
    }
}
