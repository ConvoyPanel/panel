<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\Server\Backup\BackupScheduleData;
use App\Enums\Audit\AuditEvent;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\BackupSchedules\UpdateBackupPolicyOverrideRequest;
use App\Models\BackupPolicy;
use App\Models\BackupPolicyOverride;
use App\Models\Server;
use App\Support\Backups\ServerBackupSchedules;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A client bending an admin backup policy on their own server, as far as the
 * admin allowed: a different time or keep count, or off.
 */
class BackupPolicyOverrideController
{
    public function update(UpdateBackupPolicyOverrideRequest $request, Server $server, BackupPolicy $backupPolicy)
    {
        $this->assertCovers($server, $backupPolicy);

        $override = BackupPolicyOverride::query()->firstOrNew([
            'backup_policy_id' => $backupPolicy->id,
            'server_id' => $server->id,
        ]);

        if ($request->hasCadence()) {
            $override->fillCadence($request->cadence());
            $override->keep = (int) $request->validated('keep');
        }

        if ($request->has('is_enabled')) {
            $override->is_enabled = $request->boolean('is_enabled');
        }

        $this->persist($override);

        Audit::record(
            AuditEvent::SERVER_BACKUP_POLICY_UPDATED,
            subject: $server,
            properties: [
                'policy' => $backupPolicy->name,
                'policy_uuid' => $backupPolicy->uuid,
                'changed' => $request->hasCadence() ? ['schedule'] : [],
                ...($request->has('is_enabled') ? ['is_enabled' => $override->is_enabled] : []),
            ],
        );

        return $this->row($server, $backupPolicy);
    }

    /**
     * "Reset to policy": back to the admin's timing and keep count. Whether the
     * client had turned it off is a separate choice and stays as it was.
     */
    public function reset(Request $request, Server $server, BackupPolicy $backupPolicy)
    {
        $this->assertCovers($server, $backupPolicy);

        $override = BackupPolicyOverride::query()
            ->where('backup_policy_id', $backupPolicy->id)
            ->where('server_id', $server->id)
            ->first();

        if ($override !== null) {
            $this->persist($override->clearChanges());

            Audit::record(
                AuditEvent::SERVER_BACKUP_POLICY_RESET,
                subject: $server,
                properties: ['policy' => $backupPolicy->name, 'policy_uuid' => $backupPolicy->uuid],
            );
        }

        // A POST that creates nothing; laravel-data would otherwise answer 201.
        return $this->row($server, $backupPolicy)->toResponse($request)->setStatusCode(200);
    }

    /**
     * A policy the client cannot see does not exist as far as they are told:
     * one paused by the admin, or one for other nodes.
     */
    private function assertCovers(Server $server, BackupPolicy $policy): void
    {
        if (! $policy->is_enabled || ! $policy->covers($server)) {
            throw new NotFoundHttpException;
        }
    }

    /** An override that no longer differs from its policy is not worth a row. */
    private function persist(BackupPolicyOverride $override): void
    {
        if ($override->isEmpty()) {
            if ($override->exists) {
                $override->delete();
            }

            return;
        }

        $override->save();
    }

    private function row(Server $server, BackupPolicy $policy): BackupScheduleData
    {
        $schedules = new ServerBackupSchedules($server);

        return $schedules->row($schedules->policy($policy));
    }
}
