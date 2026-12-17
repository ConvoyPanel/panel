<?php

namespace App\Services\Backups;

use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use Illuminate\Database\ConnectionInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class RestoreFromBackupService
{
    public function __construct(
        private ConnectionInterface $connection,
        private ProxmoxServerClient $serverClient,
        private ProxmoxBackupClient $proxmoxClient,
    ) {}

    public function handle(Server $server, Backup $backup)
    {
        if ($server->isSuspended() || ! $server->lifecycle->isReady()) {
            throw new BadRequestHttpException(
                'This server is not currently in a state that allows for a backup to be restored.',
            );
        }

        $stateData = $this->serverClient->setServer($server)->getState();
        if ($stateData->powerState !== PowerState::STOPPED) {
            throw new BadRequestHttpException(
                'The server needs to be stopped before a backup can be restored.',
            );
        }

        if ($backup->error_code !== null || $backup->completed_at === null) {
            throw new BadRequestHttpException(
                'This backup cannot be restored at this time: not completed or failed.',
            );
        }

        $this->connection->transaction(function () use ($server, $backup) {
            // The restored disk has the host keys it had when the backup was taken.
            $server->update([
                'lifecycle' => ServerLifecycle::RESTORING_BACKUP->value,
                'host_keys' => null,
                'host_keys_fetched_at' => null,
            ]);

            $upid = $this->proxmoxClient->setServer($server)->restore($backup);

            MonitorBackupRestorationJob::dispatch($server, $upid);
        });
    }
}
