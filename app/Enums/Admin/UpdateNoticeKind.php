<?php

namespace App\Enums\Admin;

/** The update notices on the admin dashboard. Each is dismissed on its own. */
enum UpdateNoticeKind: string
{
    case PANEL = 'panel';
    case ANCHOR = 'anchor';

    /** Nodes on an Anchor that doesn't check the panel's replies. */
    case ANCHOR_SECURITY = 'anchor_security';

    case PROXMOX = 'proxmox';
}
