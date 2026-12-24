<?php

namespace App\Enums\Admin;

/** The update notices on the admin dashboard. Each is dismissed on its own. */
enum UpdateNoticeKind: string
{
    case PANEL = 'panel';
    case ANCHOR = 'anchor';

    /** One for each major version. */
    case PROXMOX = 'proxmox';
}
