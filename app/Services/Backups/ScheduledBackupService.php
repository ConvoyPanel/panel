<?php

namespace App\Services\Backups;

use App\Enums\Server\Backup\BackupErrorCode;
use App\Exceptions\Service\Backup\BackupStorageFullException;
use App\Exceptions\Service\Backup\TooManyBackupsException;
use App\Models\Backup;
use App\Models\Server;
use App\Support\Backups\BackupDeletionProgress;
use App\Support\Backups\ScheduledBackupSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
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

    /**
     * @return bool whether the run is over. If not, a backup that has to go first is still being
     *              deleted, and this has to be called again.
     */
    public function run(Server $server, ScheduledBackupSource $source, CarbonImmutable $scheduledFor): bool
    {
        $storage = $server->backupStorage();

        // Nothing to record a failure against: a backup row needs a storage.
        if ($storage === null) {
            Log::warning('A scheduled backup came due on a node with no backup storage.', [
                'server' => $server->uuid,
                'source' => $source->trigger->value,
                'source_id' => $source->id,
            ]);

            return true;
        }

        if ($this->isWaitingForDeletion($server)) {
            return false;
        }

        $replacing = $this->lastOneToReplace($server, $source);

        if ($replacing === null && ! $this->makeRoom($server, $source)) {
            if ($this->isWaitingForDeletion($server)) {
                return false;
            }

            $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::LIMIT_REACHED,
                $this->isFull($server)
                    ? __('The server has used its backup storage allowance.')
                    : trans_choice('The server already holds its limit of :count backup.|The server already holds its limit of :count backups.', $server->backup_count_limit),
            );

            return true;
        }

        try {
            $this->creationService->create(
                server: $server,
                name: $source->backupName($scheduledFor),
                mode: $source->mode,
                compressionType: $source->compressionType,
                isLocked: false,
                throttle: false,
                attributes: $source->attributes($scheduledFor),
                replacing: $replacing,
            );
        } catch (TooManyBackupsException|BackupStorageFullException $exception) {
            // Another backup started between makeRoom() and here.
            $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::LIMIT_REACHED,
                $exception->getMessage(),
            );
        } catch (Throwable $exception) {
            $message = $exception->getMessage() ?: class_basename($exception);

            $this->fail(
                $server,
                $source,
                $scheduledFor,
                $storage->id,
                BackupErrorCode::classify($message),
                $message,
            );
        }

        return true;
    }

    /**
     * The source's only good backup, when the server is at a limit and has room without it.
     *
     * It isn't deleted ahead of the new one, which may fail and leave the server with none. The
     * server goes one over its limit instead, until {@see BackupRetentionService} deletes the old
     * one after the new one has succeeded.
     */
    private function lastOneToReplace(Server $server, ScheduledBackupSource $source): ?Backup
    {
        if ($this->hasRoom($server)) {
            return null;
        }

        $own = $this->rotatable($server, $source);

        return $source->keep <= 1 && $own->count() === 1 && $this->hasRoom($server, without: $own) ? $own->first() : null;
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

        $own = $this->rotatable($server, $source);

        if ($own->count() < max($source->keep, 2)) {
            return false;
        }

        // Proxmox has just refused to delete it, and would again.
        if (BackupDeletionProgress::hasFailed($own->first())) {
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

    /**
     * Whether there will be room once Proxmox has deleted what it is deleting.
     *
     * @phpstan-impure {@see self::makeRoom()} starts such a deletion.
     */
    private function isWaitingForDeletion(Server $server): bool
    {
        if ($this->hasRoom($server)) {
            return false;
        }

        $deleting = $server->backups()->nonFailed()->get()->filter(BackupDeletionProgress::isRunning(...));

        return $deleting->isNotEmpty() && $this->hasRoom($server, without: $deleting);
    }

    /**
     * The source's good backups that aren't locked or being deleted, oldest first.
     *
     * @return Collection<int, Backup>
     */
    private function rotatable(Server $server, ScheduledBackupSource $source): Collection
    {
        return $source->backupsOn($server)
            ->successful()
            ->where('is_locked', false)
            ->oldest('completed_at')
            ->get()
            ->reject(BackupDeletionProgress::isRunning(...))
            ->values();
    }

    /** @param  ?Collection<int, Backup>  $without  backups to leave out of the count */
    private function hasRoom(Server $server, ?Collection $without = null): bool
    {
        $limit = $server->backup_count_limit;
        $count = $server->backups()->nonFailed()->count() - ($without?->count() ?? 0);

        return ($limit < 0 || $count < $limit)
            && ! $this->isFull($server, freed: (int) $without?->sum(fn (Backup $backup): int => $backup->sizeFreedByDeletion()));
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
    ): void {
        Backup::create([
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
