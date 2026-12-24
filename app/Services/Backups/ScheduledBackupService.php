<?php

namespace App\Services\Backups;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Exceptions\Service\Backup\BackupStorageFullException;
use App\Exceptions\Service\Backup\TooManyBackupsException;
use App\Models\Backup;
use App\Models\Server;
use App\Support\Backups\ScheduledBackupSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Takes one scheduled backup of one server.
 *
 * A schedule that comes due has nobody waiting on it, so nothing here throws a
 * refusal back: a run that cannot happen is written down as a failed backup,
 * which is where the client and the policy list both look for it.
 */
class ScheduledBackupService
{
    public function __construct(
        private BackupCreationService $creationService,
        private BackupDeletionService $deletionService,
    ) {}

    public function run(Server $server, ScheduledBackupSource $source, CarbonImmutable $scheduledFor): ?Backup
    {
        $storage = $server->backupStorage();

        // Nothing to record a failure against: a backup row needs a storage.
        if ($storage === null) {
            Log::warning('A scheduled backup came due on a node with no backup storage.', [
                'server' => $server->uuid,
                'source' => $source->trigger->value,
                'source_id' => $source->id,
            ]);

            return null;
        }

        if (! $this->makeRoom($server, $source)) {
            return $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::LIMIT_REACHED,
                $this->isFull($server)
                    ? __('The server has used its backup storage allowance.')
                    : trans_choice('The server already holds its limit of :count backup.|The server already holds its limit of :count backups.', $server->backup_count_limit),
            );
        }

        try {
            return $this->creationService->create(
                server: $server,
                name: $source->backupName($scheduledFor),
                mode: $source->mode,
                compressionType: $source->compressionType,
                isLocked: false,
                throttle: false,
                attributes: $source->attributes($scheduledFor),
            );
        } catch (TooManyBackupsException|BackupStorageFullException $exception) {
            // Another backup started between makeRoom() and here.
            return $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::LIMIT_REACHED,
                $exception->getMessage(),
            );
        } catch (Throwable $exception) {
            $message = $exception->getMessage() ?: class_basename($exception);

            return $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::classify($message),
                $message,
            );
        }
    }

    /**
     * Free a slot when the server is at its backup count or storage limit.
     *
     * Only by rotating this source's own oldest backup, and only once it holds
     * its full count: retention would delete that one as soon as the new backup
     * finished anyway, so this only brings the deletion forward. Anything else
     * on the server belongs to somebody else's decision.
     */
    private function makeRoom(Server $server, ScheduledBackupSource $source): bool
    {
        if ($this->hasRoom($server)) {
            return true;
        }

        $own = $source->backupsOn($server)
            ->successful()
            ->where('is_locked', false)
            ->oldest('completed_at')
            ->get();

        if ($own->count() < $source->keep) {
            return false;
        }

        // On a backup server newer backups still use most of its data, so it could go for nothing.
        if ($this->isFull($server, freed: $own->first()->sizeFreedByDeletion())) {
            return false;
        }

        try {
            $this->deletionService->handle($own->first());
        } catch (Throwable $exception) {
            Log::warning('Could not rotate out a scheduled backup to make room.', [
                'backup' => $own->first()->uuid,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        return $this->hasRoom($server);
    }

    private function hasRoom(Server $server): bool
    {
        $limit = $server->backup_count_limit;

        return ($limit < 0 || $server->backups()->nonFailed()->count() < $limit) && ! $this->isFull($server);
    }

    private function isFull(Server $server, int $freed = 0): bool
    {
        return $server->backup_size_limit >= 0 && $server->nonFailedBackupSize() - $freed >= $server->backup_size_limit;
    }

    private function fail(
        Server $server,
        ScheduledBackupSource $source,
        CarbonImmutable $scheduledFor,
        int $storageId,
        BackupErrorCode $code,
        string $message,
    ): Backup {
        return Backup::create([
            ...$source->attributes($scheduledFor),
            'uuid' => Uuid::uuid4()->toString(),
            'server_id' => $server->id,
            'storage_id' => $storageId,
            'name' => $source->backupName($scheduledFor),
            'is_locked' => false,
            'size' => 0,
            'error_code' => $code,
            'error_message' => $message,
            'completed_at' => CarbonImmutable::now(),
        ]);
    }
}
