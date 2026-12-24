<?php

namespace App\Enums\Node;

/** The software on a node the panel watches for updates. */
enum NodeUpdateKind: string
{
    case ANCHOR = 'anchor';
    case PROXMOX = 'proxmox';
    case KERNEL = 'kernel';
    case QEMU = 'qemu';
}
