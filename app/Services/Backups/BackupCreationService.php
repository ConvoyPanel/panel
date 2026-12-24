<?php

namespace App\Services\Backups;

use App\Enums\Server\BackupCompressionType;
use App\Enums\Server\BackupMode;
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
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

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
    ): ?Backup {
        // The server's row is locked while the limits are checked and the backup is recorded.
        // Requests sent at once would otherwise all count the same backups.
        return $this->connection->transaction(function () use ($server, $name, $mode, $compressionType, $isLocked, $throttle, $attributes) {
            $limits = Server::query()->lockForUpdate()->findOrFail($server->id);

            $this->assertAllowed($limits, $throttle);

            $storage = $server->node->backupStorage();
            if (is_null($storage)) {
                throw new ConflictHttpException(__('No backup-capable storage is configured for this node.'));
            }

            $backup = Backup::create([
                ...$attributes,
                'uuid' => Uuid::uuid4()->toString(),
                'server_id' => $server->id,
                'storage_id' => $storage->id,
                'name' => $name,
                'is_locked' => $isLocked,
                'size' => 0,
            ]);

            $upid = $this->proxmoxClient->setServer($server)->backup(
                $mode,
                $compressionType,
                $storage->name,
            );

            MonitorBackupJob::dispatch($backup, $upid)->afterCommit();

            return $backup;
        });
    }

    private function assertAllowed(Server $server, bool $throttle): void
    {
        // The throttle stops a person from hammering the button. A schedule
        // firing on time is not that, and two of them sharing a minute would
        // otherwise trip it on their own.
        $limit = config('backups.throttles.limit');
        $period = config('backups.throttles.period');
        if ($throttle && $period > 0) {
            $previous = BackupThrottle::startsOf($server, $period);
            if ($previous->count() >= $limit) {
                $message = __('Only :limit backups may be generated within a :period second span of time.', ['limit' => $limit, 'period' => $period]);

                throw new TooManyRequestsHttpException(
                    // The next is allowed once the oldest that fills the limit no longer counts.
                    (int) ceil(CarbonImmutable::now()->diffInSeconds(
                        ($previous->get($previous->count() - $limit) ?? CarbonImmutable::now())->addSeconds($period),
                    )),
                    $message,
                );
            }
        }

        $successful = $server->backups()->nonFailed();
        if ($server->backup_count_limit >= 0 && $successful->count() >= $server->backup_count_limit) {
            throw new TooManyBackupsException($server->backup_count_limit);
        }

        // A backup's size is only known once it is written, so the last one may go over.
        if ($server->backup_size_limit >= 0 && $server->nonFailedBackupSize() >= $server->backup_size_limit) {
            throw new BackupStorageFullException($server->backup_size_limit);
        }
    }
}
