<?php

namespace App\Http\Controllers\Admin\Servers;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Controllers\Client\Servers\BackupController as ClientBackupController;
use App\Models\Server;

/**
 * A server's backups: list, take, lock, restore, delete.
 *
 * The client controller, served to the admin and application APIs. It is a subclass rather than
 * a second route to the same class so that Wayfinder keeps emitting one plain route object for
 * the client screens instead of a dict keyed by URI.
 */
class BackupController extends ClientBackupController
{
    /** Applies the plan, network and firewall settings that failed to apply after a restore. */
    public function applySettings(Server $server)
    {
        $this->restoreFromBackupService->applySettingsAgain($server);

        Audit::record(AuditEvent::ADMIN_SERVER_RESTORE_SETTINGS_APPLIED, subject: $server);

        return response()->noContent();
    }
}
