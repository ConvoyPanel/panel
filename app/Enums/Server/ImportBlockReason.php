<?php

namespace App\Enums\Server;

/**
 * Why a guest can't be imported at all. A key, not a sentence: the frontend
 * words it (`features/servers/import/copy.ts`).
 */
enum ImportBlockReason: string
{
    /** Proxmox holds a lock on it (backup, migration, ...). Property: `lock`. */
    case Locked = 'locked';

    /** A template, which Convoy manages as an image. */
    case Template = 'template';

    /** Its VMID is already a server in Convoy, or one is being migrated there. */
    case VmidTaken = 'vmid_taken';

    /** A disk sits on a storage Convoy hasn't discovered on that node. Properties: `disk`, `storage`. */
    case StorageUnknown = 'storage_unknown';

    /**
     * `ipconfig0` is DHCP, `auto`, or missing. Convoy can't see the address
     * the guest uses, so it can't hold it.
     */
    case NoStaticIp = 'no_static_ip';
}
