<?php

namespace App\Enums\Server;

use App\Services\Servers\CutOffExportService;

/** What an export that was cut off has left on the source guest; see {@see CutOffExportService}. */
enum CutOffExport
{
    /** Nothing, or nothing anymore. */
    case CLEARED;

    /** Its lock. It's being cleared, or there is nothing to do but to look again later. */
    case WAITING;

    /** Its lock, which can't be cleared for now, and the guest is held paused. Starting it lets it run. */
    case PAUSED;

    /** Its lock, which can't be cleared for now, but the guest runs. */
    case RUNNING;
}
