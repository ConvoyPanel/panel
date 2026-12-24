<?php

namespace App\Http\Controllers\Client\Servers;

use App\Data\PaginationMeta;
use App\Data\Server\Backup\BackupEloquentData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Facades\Audit;
use App\Http\Requests\Client\Servers\Backups\DeleteBackupRequest;
use App\Http\Requests\Client\Servers\Backups\RestoreBackupRequest;
use App\Http\Requests\Client\Servers\Backups\StoreBackupRequest;
use App\Http\Requests\Client\Servers\Backups\UpdateBackupRequest;
use App\Models\Backup;
use App\Models\Server;
use App\Models\Sorts\SortsByExpression;
use App\Services\Backups\BackupCreationService;
use App\Services\Backups\BackupDeletionService;
use App\Services\Backups\BackupLockService;
use App\Services\Backups\RestoreFromBackupService;
use App\Support\Api\QueryBuilder;
use App\Support\PerPage;
use Illuminate\Http\Request;

class BackupController
{
    public function __construct(
        private BackupCreationService $backupCreationService,
        private BackupDeletionService $backupDeletionService,
        private BackupLockService $backupLockService,
        protected RestoreFromBackupService $restoreFromBackupService,
    ) {}

    public function index(Request $request, Server $server)
    {
        $backups = QueryBuilder::for(Backup::query()->with(['schedule:id,name', 'policy:id,name', 'storage.nodes', 'node']))
            ->where('backups.server_id', $server->id)
            ->allowedFilters(['name'])
            ->defaultSort('-created_at')
            ->allowedSorts([
                'created_at',
                'completed_at',
                SortsByExpression::text('name', 'backups.name'),
                // A failed or unfinished backup has no file to measure.
                SortsByExpression::named(
                    'size',
                    'case when backups.error_code is null and backups.completed_at is not null then '.Backup::COUNTED_SIZE.' end',
                ),
                SortsByExpression::named('created_at', 'backups.created_at'),
            ])
            ->paginate(PerPage::from($request, 20, 50));

        $server->loadMissing('disks');

        // One server and node, so that whether the node can read each backup is asked once.
        foreach ($backups->items() as $backup) {
            $backup->setRelation('server', $server);
        }

        // Both quota figures span every non-failed backup, not just the current
        // page, so they are aggregated separately from the paginator.
        return [
            ...PaginationMeta::paginate($backups, BackupEloquentData::class),
            'meta' => [
                'backup_count' => $server->backups()->nonFailed()->count(),
                'backup_size' => $server->nonFailedBackupSize(),
                'can_compress' => $server->backupStorage()?->compressesBackups() ?? true,
            ],
        ];
    }

    public function store(StoreBackupRequest $request, Server $server)
    {
        // Held in a variable because the audit entry below wants it too. It is an option for
        // how Proxmox takes the backup, not something stored against the row -- reading it back
        // off the model, as this used to, recorded a null on every backup ever created.
        $mode = $request->enum('mode', BackupMode::class);

        $backup = $this->backupCreationService
            ->create(
                server: $server,
                name: $request->name,
                mode: $mode,
                compressionType: $request->enum('compression_type', BackupCompressionType::class),
                isLocked: $request->boolean('is_locked'),
            );

        // Subject is the server, not the backup: the feed people read is the server's, and a
        // backup that is later deleted would take its own history with it.
        Audit::record(
            AuditEvent::SERVER_BACKUP_CREATED,
            subject: $server,
            properties: [
                'backup' => $backup->name,
                'backup_uuid' => $backup->uuid,
                'mode' => $mode?->value,
                'is_locked' => $backup->is_locked,
            ],
        );

        return BackupEloquentData::from($backup);
    }

    public function restore(RestoreBackupRequest $request, Server $server, Backup $backup)
    {
        $isConfirmed = $request->canConfirmGuest() && $request->boolean('confirm_guest');

        $this->restoreFromBackupService->handle(
            $server,
            $backup,
            canConfirm: $request->canConfirmGuest(),
            isConfirmed: $isConfirmed,
            shutsDown: $request->boolean('shut_down'),
        );

        Audit::record(
            AuditEvent::SERVER_BACKUP_RESTORED,
            subject: $server,
            properties: [
                'backup' => $backup->name,
                'backup_uuid' => $backup->uuid,
                ...($isConfirmed ? ['confirmed_guest' => $backup->guest_uuid] : []),
            ],
        );

        return response()->noContent();
    }

    /** Locks a backup against deletion, or unlocks it. */
    public function update(UpdateBackupRequest $request, Server $server, Backup $backup)
    {
        if ($this->backupLockService->handle($backup, $request->boolean('is_locked'))) {
            Audit::record(
                $backup->is_locked ? AuditEvent::SERVER_BACKUP_LOCKED : AuditEvent::SERVER_BACKUP_UNLOCKED,
                subject: $server,
                properties: ['backup' => $backup->name, 'backup_uuid' => $backup->uuid],
            );
        }

        return BackupEloquentData::from($backup);
    }

    public function destroy(DeleteBackupRequest $request, Server $server, Backup $backup)
    {
        // Read before the delete: afterwards the model's attributes are all that is left of it.
        $properties = ['backup' => $backup->name, 'backup_uuid' => $backup->uuid];

        $this->backupDeletionService->handle($backup);

        Audit::record(AuditEvent::SERVER_BACKUP_DELETED, subject: $server, properties: $properties);

        return response()->noContent();
    }
}
