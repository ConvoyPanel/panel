<?php

namespace App\Http\Controllers\Client\Servers;

use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\BackupSchedules\StoreBackupScheduleRequest;
use App\Http\Requests\Client\Servers\BackupSchedules\UpdateBackupScheduleRequest;
use App\Models\BackupSchedule;
use App\Models\Server;
use App\Support\Backups\ServerBackupSchedules;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A server's backup schedules: the client's own, and the admin policies that
 * cover it, in one list. Changing a policy goes through
 * {@see BackupPolicyOverrideController}.
 */
class BackupScheduleController
{
    /** @response array{data: list<BackupScheduleData>, meta: array{limit: int, committed: int, canCompress: bool, canManage: bool}} */
    public function index(Request $request, Server $server)
    {
        $schedules = new ServerBackupSchedules($server);

        return [
            'data' => $schedules->rows(),
            'meta' => [
                // -1 is "no limit", the same as on the server itself.
                'limit' => $server->backup_count_limit,
                'committed' => $schedules->committed(),
                'canCompress' => $server->node->backupStorage()?->compressesBackups() ?? true,
                'canManage' => $request->user()->can('manageBackupSchedules', $server),
            ],
        ];
    }

    public function store(StoreBackupScheduleRequest $request, Server $server)
    {
        $schedule = new BackupSchedule([
            'server_id' => $server->id,
            ...$request->safe()->only(['name', 'keep', 'mode', 'compression_type', 'is_enabled']),
        ]);
        $schedule->fillCadence($request->cadence())->save();

        Audit::record(
            AuditEvent::SERVER_BACKUP_SCHEDULE_CREATED,
            subject: $server,
            properties: ['schedule' => $schedule->name, 'schedule_uuid' => $schedule->uuid],
        );

        return (new ServerBackupSchedules($server))->row($schedule);
    }

    public function update(UpdateBackupScheduleRequest $request, Server $server, BackupSchedule $backupSchedule)
    {
        $backupSchedule->fill($request->safe()->only(['name', 'keep', 'mode', 'compression_type', 'is_enabled']));

        if ($request->hasCadence()) {
            $backupSchedule->fillCadence($request->cadence());
        }

        $backupSchedule->save();

        Audit::record(
            AuditEvent::SERVER_BACKUP_SCHEDULE_UPDATED,
            subject: $server,
            properties: [
                'schedule' => $backupSchedule->name,
                'schedule_uuid' => $backupSchedule->uuid,
                'changed' => $backupSchedule->getChangedAttributeNames(),
            ],
        );

        return (new ServerBackupSchedules($server))->row($backupSchedule);
    }

    /**
     * Its backups stay. They are no longer anybody's to rotate, so they sit
     * with the manual ones until somebody deletes them.
     */
    public function destroy(Server $server, BackupSchedule $backupSchedule): Response
    {
        $properties = ['schedule' => $backupSchedule->name, 'schedule_uuid' => $backupSchedule->uuid];

        $backupSchedule->delete();

        Audit::record(AuditEvent::SERVER_BACKUP_SCHEDULE_DELETED, subject: $server, properties: $properties);

        return response()->noContent();
    }
}
