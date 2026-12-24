<?php

namespace App\Enums\Server;

/**
 * Why a server is flagged for a human. Stored as this key with a properties
 * bag beside it (`servers.flag_properties`), never as a sentence: the wording
 * lives on the frontend, so it can be reworded or translated without a
 * migration. Same split as the audit log.
 *
 * Every reason is re-checked on each poll and cleared once it no longer holds
 * (see ServerPlacementService).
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
     * Migrated, but the panel couldn't confirm the source node deleted its
     * copy of the guest. Properties: `node`, `node_id`, `vmid` (the source's),
     * and `is_running` when that copy is running beside the server.
     */
    case MIGRATION_SOURCE_UNCONFIRMED = 'migration_source_unconfirmed';

    /**
     * A backup was restored, but the server's plan, network and firewall
     * couldn't be written back. The guest has the backup's, which can include
     * an address another server has now, so it can't be started. Cleared by
     * applying them again, or by another restore or a rebuild.
     */
    case RESTORE_INCOMPLETE = 'restore_incomplete';

    /**
     * The server's node answers, but its VM isn't there or elsewhere in the
     * cluster: the node was reinstalled, or the VM was deleted in Proxmox.
     * Properties: `vmid`, `node`.
     */
    case GUEST_MISSING = 'guest_missing';

    /**
     * Whether the flag puts the server's recorded node or bridge in doubt.
     * Network changes and migrations wait for those, because they act on
     * that record. A leftover copy elsewhere doesn't make the record wrong,
     * and a missing VM is brought back where the record says it was.
     */
    public function doubtsPlacement(): bool
    {
        return ! in_array($this, [
            self::MIGRATION_SOURCE_UNCONFIRMED,
            self::RESTORE_INCOMPLETE,
            self::GUEST_MISSING,
        ], true);
    }
}
