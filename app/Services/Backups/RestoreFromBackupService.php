<?php

namespace App\Services\Backups;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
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
                __('This server is not currently in a state that allows for a backup to be restored.'),
            );
        }

        $stateData = $this->serverClient->setServer($server)->getState();
        if ($stateData->powerState !== PowerState::STOPPED) {
            throw new BadRequestHttpException(
                __('The server needs to be stopped before a backup can be restored.'),
            );
        }

        if ($backup->error_code !== null || $backup->completed_at === null) {
            throw new BadRequestHttpException(
                __('This backup cannot be restored at this time: not completed or failed.'),
            );
        }

        $this->connection->transaction(function () use ($server, $backup) {
            // The restored disk has the host keys it had when the backup was taken.
            $server->update([
                'lifecycle' => ServerLifecycle::RESTORING_BACKUP->value,
                'host_keys' => null,
                'host_keys_fetched_at' => null,
            ]);

            // A deployment, so the restore's progress screen shows the restore
            // rather than the last install, and a failure keeps its reason.
            $deployment = $server->deployments()->create([
                'type' => DeploymentType::RESTORE,
                'status' => DeploymentStatus::RUNNING,
                'should_start_on_completion' => false,
                'requested_at' => now(),
                'started_at' => now(),
            ]);

            $step = $deployment->addSteps([[
                'name' => 'restore-backup',
                'status' => DeploymentStatus::PENDING,
                'progress_mode' => ProgressMode::INDETERMINATE,
            ]])->first();

            $step->kickOnce(fn () => $this->proxmoxClient->setServer($server)->restore($backup));

            MonitorBackupRestorationJob::dispatch($server, $step->task_upid, $backup->id);
        });
    }
}
