<?php

namespace App\Enums\Node;

/** The software on a node the panel watches for updates. */
enum NodeUpdateKind: string
{
    case ANCHOR = 'anchor';

    /** Anchor versions that don't check the panel's replies. */
    case ANCHOR_SECURITY = 'anchor_security';

    case PROXMOX = 'proxmox';
    case KERNEL = 'kernel';
    case QEMU = 'qemu';
}
