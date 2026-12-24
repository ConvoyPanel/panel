<?php

namespace App\Services\Backups;

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Service\Backup\BackupStorageFullException;
use App\Exceptions\Service\Backup\TooManyBackupsException;
use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Support\Backups\BackupThrottle;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;

class BackupCreationService
{
    public function __construct(
        private ConnectionInterface $connection,
        private ProxmoxBackupClient $proxmoxClient,
    ) {}

    public function create(
        Server $server,
        string $name,
        BackupMode $mode,
        BackupCompressionType $compressionType,
        ?bool $isLocked = false,
        bool $throttle = true,
        // Extra columns for the row, such as which schedule took it.
        array $attributes = [],
        // The one that goes once this one has succeeded, which doesn't count toward the limits.
        ?Backup $replacing = null,
    ): ?Backup {
        // The server's row is locked while the limits are checked and the backup is recorded.
        // Requests sent at once would otherwise all count the same backups.
        return $this->connection->transaction(function () use ($server, $name, $mode, $compressionType, $isLocked, $throttle, $attributes, $replacing) {
            $limits = Server::query()->lockForUpdate()->findOrFail($server->id);

            $this->assertAllowed($limits, $throttle, $replacing);

            $storage = $server->backupStorage();
            if (is_null($storage)) {
                throw RefusedException::conflict('no_backup_storage', __('No backup-capable storage is configured for this node.'));
            }

            $backup = Backup::create([
                ...$attributes,
                'uuid' => Uuid::uuid4()->toString(),
                'server_id' => $server->id,
                'storage_id' => $storage->id,
                'node_id' => $server->node_id,
                'name' => $name,
                'is_locked' => $isLocked,
                'size' => 0,
            ]);

            $upid = $this->proxmoxClient->setServer($server)->backup(
                $mode,
                $compressionType,
                $storage->name,
            );

            $backup->update(['task_upid' => $upid]);

            MonitorBackupJob::dispatch($backup, $upid)->afterCommit();

            return $backup;
        });
    }

    private function assertAllowed(Server $server, bool $throttle, ?Backup $replacing): void
    {
        // The throttle stops a person from hammering the button. A schedule
        // firing on time is not that, and two of them sharing a minute would
        // otherwise trip it on their own.
        $limit = config('backups.throttles.limit');
        $period = config('backups.throttles.period');
        if ($throttle && $period > 0) {
            $previous = BackupThrottle::startsOf($server, $period);
            if ($previous->count() >= $limit) {
                $message = __('Only :limit backups can be taken in :period seconds. Try again later.', ['limit' => $limit, 'period' => $period]);

                throw RefusedException::tooManyRequests(
                    'backup_rate_limited',
                    $message,
                    // The next is allowed once the oldest that fills the limit no longer counts.
                    (int) ceil(CarbonImmutable::now()->diffInSeconds(
                        ($previous->get($previous->count() - $limit) ?? CarbonImmutable::now())->addSeconds($period),
                    )),
                );
            }
        }

        // It may have been deleted or locked since, and one that is locked stays.
        $replaced = $replacing === null ? null : $server->backups()->successful()->where('is_locked', false)->find($replacing->id);
        $count = $server->backups()->nonFailed()->count() - ($replaced === null ? 0 : 1);
        $size = $server->nonFailedBackupSize() - ($replaced?->sizeFreedByDeletion() ?? 0);

        if ($server->backup_count_limit >= 0 && $count >= $server->backup_count_limit) {
            throw new TooManyBackupsException($server->backup_count_limit);
        }

        // A backup's size is only known once it is written, so the last one may go over.
        if ($server->backup_size_limit >= 0 && $size >= $server->backup_size_limit) {
            throw new BackupStorageFullException($server->backup_size_limit);
        }
    }
}
