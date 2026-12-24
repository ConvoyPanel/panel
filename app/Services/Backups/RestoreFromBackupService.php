<?php

namespace App\Services\Backups;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\ApplyRestoredSettingsJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Models\Backup;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\FirewallSnapshotService;
use App\Services\Servers\GuestIdentityService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\RestorePlan;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Restores a backup over a server. The backup decides the data; the panel decides the plan,
 * the network and the firewall. Everything that could refuse the restore is checked before the
 * guest is touched.
 */
class RestoreFromBackupService
{
    public function __construct(
        private ConnectionInterface $connection,
        private ProxmoxServerClient $serverClient,
        private ProxmoxBackupClient $proxmoxClient,
        private ProxmoxConfigClient $configClient,
        private RestorePlanner $planner,
        private RestoredGuestService $guest,
        private FirewallSnapshotService $firewall,
        private GuestIdentityService $identity,
    ) {}

    public function handle(Server $server, Backup $backup): void
    {
        $this->assertRestorable($server);

        if ($backup->error_code !== null || $backup->completed_at === null) {
            throw RefusedException::badRequest(
                'backup_not_restorable',
                __("This backup isn't finished or it failed, so it can't be restored."),
            );
        }

        if (! $server->node->storages()->whereKey($backup->storage_id)->exists()) {
            throw $this->backupElsewhere();
        }

        // A failed install may have left no guest, and then the backup makes a new one.
        $hasFailedInstall = $server->lifecycle === ServerLifecycle::INSTALL_FAILED;
        $hasGuest = $this->identity->assertReplaceable($server);

        if (! $hasGuest && ! $hasFailedInstall) {
            throw new GuestIdentityException(VmidOwner::NO_GUEST, $server->vmid);
        }

        if ($hasGuest && $this->serverClient->setServer($server)->getState()->powerState !== PowerState::STOPPED) {
            throw RefusedException::badRequest(
                'server_not_stopped',
                __('Shut the server down before restoring a backup.'),
            );
        }

        $contents = $this->contents($server, $backup);
        $unfinished = $this->unfinished($server);
        $plan = $this->planner->plan(
            $server,
            $backup,
            $contents,
            $hasGuest ? $this->configClient->setServer($server)->getRawConfig() : [],
            $unfinished,
        );
        $this->planner->assertFits($server, $plan);
        // After an unfinished restore the guest can have a backup's firewall, so the one saved
        // before it is the server's. A failed install has none, and the backup's stays.
        $firewall = $unfinished->firewall ?? ($hasFailedInstall ? null : $this->firewall->capture($server));
        $plan = $firewall === null ? $plan : $plan->withFirewall($firewall);

        $this->connection->transaction(function () use ($server, $backup, $plan, $hasFailedInstall) {
            // Two requests can both have come this far.
            $this->assertRestorable(Server::query()->lockForUpdate()->findOrFail($server->id));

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
                'context' => ['restore' => $plan->toArray(), 'after_failed_install' => $hasFailedInstall],
                'requested_at' => now(),
                'started_at' => now(),
            ]);

            $step = $deployment->addSteps([
                [
                    'name' => 'restore-backup',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
                [
                    'name' => 'apply-settings',
                    'status' => DeploymentStatus::PENDING,
                    'progress_mode' => ProgressMode::INDETERMINATE,
                ],
            ])->first();

            $step->kickOnce(fn () => $this->start($server, $backup, $plan));

            MonitorBackupRestorationJob::dispatch($server, $step->task_upid, $backup->id)->afterCommit();
        });
    }

    /**
     * Applies the settings of a restore that finished without them. The guest is as the
     * restore left it, and so is the plan kept with it.
     */
    public function applySettingsAgain(Server $server): void
    {
        $this->connection->transaction(function () use ($server) {
            $locked = Server::query()->lockForUpdate()->findOrFail($server->id);
            $deployment = $locked->deployments()->latest('id')->first();

            if ($locked->flag_reason !== ServerFlagReason::RESTORE_INCOMPLETE
                || ! $locked->lifecycle->isReady()
                || ! isset($deployment?->context['restore'])) {
                throw RefusedException::conflict('no_settings_to_apply', __("This server has no restore whose settings weren't applied."));
            }

            $deployment->steps()->where('name', 'apply-settings')->update([
                'status' => DeploymentStatus::PENDING,
                'started_at' => null,
                'completed_at' => null,
                'error_code' => null,
                'error_message' => null,
            ]);
            $deployment->update(['status' => DeploymentStatus::RUNNING, 'started_at' => now(), 'completed_at' => null]);
            $server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP]);

            ApplyRestoredSettingsJob::dispatch($deployment)->afterCommit();
        });
    }

    private function assertRestorable(Server $server): void
    {
        $isRestorable = $server->lifecycle->isReady() || $server->lifecycle === ServerLifecycle::INSTALL_FAILED;

        if ($server->isSuspended() || ! $isRestorable) {
            throw RefusedException::badRequest(
                'server_busy',
                __("This server is busy or suspended, so a backup can't be restored right now."),
            );
        }
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function contents(Server $server, Backup $backup): BackupContents
    {
        try {
            $contents = BackupContents::fromConfig($this->proxmoxClient->setServer($server)->getArchivedConfig($backup));
        } catch (RequestException $e) {
            // Members of a cluster share a storage's name, not what a local one holds, so a
            // backup taken before a migration can be on the node the server left.
            if (FailureCause::classify($e->getMessage()) === FailureCause::VolumeMissing
                || preg_match('/no such (volume|file)|unable to (open|find)|does not exist/i', $e->getMessage()) === 1) {
                throw $this->backupElsewhere();
            }

            throw $e;
        }

        if ($contents->disks === [] || $contents->bootSlot === null) {
            throw RefusedException::conflict('backup_has_no_disks', __("This backup has no disks to restore. The server wasn't changed."));
        }

        return $contents;
    }

    private function backupElsewhere(): RefusedException
    {
        return RefusedException::conflict(
            'backup_on_other_node',
            __("This backup's file isn't on the server's node, so it can't be restored. That happens when the server has moved to another node since the backup."),
        );
    }

    /**
     * Detaches what the restore would delete, then starts it. If it doesn't start, the disks go
     * straight back.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function start(Server $server, Backup $backup, RestorePlan $plan): string
    {
        try {
            $this->guest->detach($server, $plan);

            return $this->proxmoxClient->setServer($server)->restore($backup);
        } catch (Throwable $e) {
            if ($plan->slotsToDetach() !== []) {
                try {
                    $this->guest->reattach($server, $plan);
                } catch (Throwable $reattach) {
                    report($reattach);
                }
            }

            throw $e;
        }
    }

    /**
     * The plan of the last restore, when what it had to do afterwards wasn't done. A rebuild
     * since then makes it moot.
     */
    private function unfinished(Server $server): ?RestorePlan
    {
        $last = $server->deployments()->latest('id')->first();

        return $last?->type === DeploymentType::RESTORE && isset($last->context['restore'])
            ? RestorePlan::fromArray($last->context['restore'])
            : null;
    }
}
