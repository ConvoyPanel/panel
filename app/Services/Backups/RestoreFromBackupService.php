<?php

namespace App\Services\Backups;

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Data\Server\Proxmox\Backup\BackupData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\FailureCause;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\AgentUnavailableException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupArchiveMissingException;
use App\Exceptions\Service\Backup\BackupKeyMissingException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Facades\Audit;
use App\Jobs\Server\ApplyRestoredSettingsJob;
use App\Jobs\Server\FindRestoreTaskJob;
use App\Jobs\Server\MonitorBackupRestorationJob;
use App\Jobs\Server\ShutDownForRestoreJob;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\SystemActor;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\FirewallSnapshotService;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\Power\ServerShutdown;
use App\Services\Servers\SendServerPowerCommand;
use App\Services\Servers\UnfinishedMigrationService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\RestorePlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Throwable;

/**
 * Restores a backup over a server. The backup decides the data; the panel decides the plan,
 * the network and the firewall. Everything that could refuse the restore is checked before the
 * guest is touched.
 */
class RestoreFromBackupService
{
    /** How long Proxmox may take to start a restore. After that one it doesn't list never began. */
    private const START_SECONDS = 120;

    /** Far longer than a shutdown can take, and a job that was lost to be queued again. */
    private const STALE_HOURS = 1;

    /** How far a node's clock may be from the panel's when a restore is matched by its time. */
    private const CLOCK_TOLERANCE_SECONDS = 120;

    public function __construct(
        private ConnectionInterface $connection,
        private ProxmoxServerClient $serverClient,
        private ProxmoxBackupClient $proxmoxClient,
        private ProxmoxConfigClient $configClient,
        private ProxmoxActivityClient $activity,
        private BackupArchiveService $archives,
        private RestorePlanner $planner,
        private RestoredGuestService $guest,
        private FirewallSnapshotService $firewall,
        private GuestIdentityService $identity,
        private BackupIdentityService $backupIdentity,
        private ServerShutdown $shutdown,
        private SendServerPowerCommand $power,
    ) {}

    /**
     * @param  bool  $canConfirm  whether an administrator asks, who may restore a backup Convoy
     *                            doesn't recognize as the server's
     * @param  bool  $isConfirmed  whether they confirmed that it is
     * @param  bool  $shutsDown  whether a running server is shut down first and started afterwards
     */
    public function handle(
        Server $server,
        Backup $backup,
        bool $canConfirm = false,
        bool $isConfirmed = false,
        bool $shutsDown = false,
    ): void {
        $this->assertRestorable($server);

        if ($backup->error_code !== null || $backup->completed_at === null) {
            throw RefusedException::conflict(
                'backup_not_restorable',
                __("This backup isn't finished or it failed, so it can't be restored."),
            );
        }

        // Before the server has to be shut down, in case the archive is gone or its key is missing.
        $archive = $this->archive($server, $backup);
        $config = $this->archivedConfig($server, $archive, $canConfirm);
        $contents = $this->contents($config);

        // The server's own guest, or none: it was deleted in Proxmox, the node was reinstalled, or
        // the install failed before it made one. The backup then makes a new one.
        $hasGuest = $this->identity->assertReplaceable($server);

        // After that, which records the UUID of a server that has none yet.
        $this->backupIdentity->assertOwn($server, $backup, BackupContents::valuesOf($config), $canConfirm, $isConfirmed);

        $isRunning = $hasGuest && $this->serverClient->setServer($server)->getState()->powerState !== PowerState::STOPPED;

        if ($isRunning && ! $shutsDown) {
            throw RefusedException::conflict(
                'server_not_stopped',
                __('Shut the server down before restoring a backup.'),
            );
        }

        $guestConfig = $hasGuest ? $this->configClient->setServer($server)->getRawConfig() : [];
        $plan = $this->plan($server, $backup, $contents, $guestConfig, $this->unfinished($server));

        $this->connection->transaction(function () use ($server, $backup, $archive, $plan, $hasGuest, $isRunning, $guestConfig) {
            $hasFailedInstall = $server->lifecycle === ServerLifecycle::INSTALL_FAILED;

            // Two requests can both have come this far.
            $this->assertRestorable(Server::query()->lockForUpdate()->findOrFail($server->id));

            // An administrator confirmed it, which holds for the other backups of that VM too.
            if ($backup->guest_uuid !== null && ! $server->hasHadGuest($backup->guest_uuid)) {
                $server->rememberFormerGuest($backup->guest_uuid);
            }

            // Before the server counts as being restored, which refuses a shutdown.
            if ($isRunning) {
                $this->shutdown->begin($server);
            }

            $server->update(['lifecycle' => ServerLifecycle::RESTORING_BACKUP->value]);

            // A deployment, so the restore's progress screen shows the restore
            // rather than the last install, and a failure keeps its reason.
            $deployment = $server->deployments()->create([
                'type' => DeploymentType::RESTORE,
                'status' => DeploymentStatus::RUNNING,
                'should_start_on_completion' => $isRunning,
                'context' => [
                    'backup' => ['id' => $backup->id, 'uuid' => $backup->uuid, 'name' => $backup->name],
                    'after_failed_install' => $hasFailedInstall,
                    'guest_uuid' => GuestIdentityService::uuidIn($guestConfig),
                ],
                'requested_at' => now(),
                'started_at' => now(),
            ]);

            $steps = $deployment->addSteps(array_map(fn (string $name): array => [
                'name' => $name,
                'status' => DeploymentStatus::PENDING,
                'progress_mode' => ProgressMode::INDETERMINATE,
            ], $isRunning
                ? ['shut-down-vm', 'restore-backup', 'apply-settings', 'start-vm']
                : ['restore-backup', 'apply-settings']));

            if ($isRunning) {
                $steps->first()->markRunning();

                ShutDownForRestoreJob::dispatch($steps->first())->afterCommit();

                return;
            }

            $this->restore($deployment, $archive, $plan, $hasGuest);
        });
    }

    /**
     * The restore itself, once the server it was asked for has shut down. That can take minutes, so
     * what was looked at then is looked at again.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function continue(Deployment $deployment): void
    {
        $server = $deployment->server;
        $backup = Backup::query()->find($deployment->context['backup']['id']) ?? throw BackupArchiveMissingException::gone();

        $archive = $this->archive($server, $backup);
        $contents = $this->contents($this->archivedConfig($server, $archive, canSeeReason: true));

        $guestConfig = $this->configClient->setServer($server)->getRawConfig();

        // While a server is being restored, a VM with any UUID it ever had counts as its own. This
        // has to be the one that was shut down.
        if (GuestIdentityService::uuidIn($guestConfig) !== $deployment->context['guest_uuid']) {
            throw new GuestIdentityException(VmidOwner::ANOTHER_GUEST, $server->vmid);
        }

        $plan = $this->plan($server, $backup, $contents, $guestConfig, $this->unfinished($server, $deployment));

        $this->restore($deployment, $archive, $plan, hasGuest: true);
    }

    /**
     * Whether Proxmox was asked for the restore, so that it may be overwriting the server. From
     * then on it is only followed: asking again would restore twice, and giving up would let the
     * server start with the backup's network.
     */
    public function isRequested(Deployment $deployment): bool
    {
        return isset($deployment->context['restore_requested_at'])
            || $deployment->steps()->where('name', 'restore-backup')->whereNotNull('task_upid')->exists();
    }

    /**
     * Whether it was asked for so long ago that it isn't begun anymore. A backup of the panel can
     * bring one back that waited for its server to shut down, and the server has been used since.
     */
    public function isTooLate(Deployment $deployment): bool
    {
        return now()->subHours(self::STALE_HOURS)->isAfter($deployment->requested_at) && ! $this->isRequested($deployment);
    }

    /**
     * Queues the job that takes a restore on from where it is. Each of them is unique, so this does
     * nothing for a restore that still has its job.
     */
    public function follow(Deployment $deployment): void
    {
        $steps = $deployment->steps()->get()->keyBy('name');
        $restore = $steps->get('restore-backup');

        if ($restore === null) {
            return;
        }

        if ($restore->status->isTerminal()) {
            ApplyRestoredSettingsJob::dispatch($deployment)->afterCommit();
        } elseif ($restore->task_upid !== null) {
            MonitorBackupRestorationJob::dispatch($deployment->server, $restore->task_upid, $deployment->context['backup']['id'] ?? null)->afterCommit();
        } elseif ($this->isRequested($deployment)) {
            FindRestoreTaskJob::dispatch($restore)->afterCommit();
        } elseif ($steps->has('shut-down-vm')) {
            ShutDownForRestoreJob::dispatch($steps->get('shut-down-vm'))->afterCommit();
        }
    }

    /**
     * Finds out about a restore whose request wasn't answered. Proxmox may have accepted it all the
     * same, and one it accepted overwrites the server.
     *
     * @return bool whether that is settled: the restore is followed, or it never started and was
     *              given up
     *
     * @throws RequestException when the node can't say
     * @throws ConnectionException when the node can't say
     */
    public function findTask(Deployment $deployment): bool
    {
        $server = $deployment->server;
        $requestedAt = CarbonImmutable::createFromTimestamp($deployment->context['restore_requested_at']);
        $known = DeploymentStep::query()
            ->whereRelation('deployment', 'server_id', $server->id)
            ->whereNotNull('task_upid')
            ->pluck('task_upid');

        $task = $this->activity->setServer($server)->getTasks(limitRows: 50, source: 'all')
            ->filter(fn (TaskData $task): bool => $task->type === 'qmrestore'
                && $task->targetId === (string) $server->vmid
                && $task->startTime->greaterThanOrEqualTo($requestedAt->subSeconds(self::CLOCK_TOLERANCE_SECONDS))
                && ! $known->contains($task->uniqueProcessId))
            ->sortByDesc(fn (TaskData $task) => $task->startTime->getTimestamp())
            ->first();

        if ($task !== null) {
            $deployment->steps()->where('name', 'restore-backup')->update(['task_upid' => $task->uniqueProcessId]);
            $this->follow($deployment);

            return true;
        }

        if ($requestedAt->greaterThan(now()->subSeconds(self::START_SECONDS))) {
            return false;
        }

        $this->abandon(
            $deployment,
            new ConnectionException("Proxmox didn't answer when it was asked to restore the backup, and didn't start it."),
            keepsPlan: ! $this->putDisksBack($deployment),
        );

        return true;
    }

    /**
     * Puts the disks back that were taken off for a restore that never started.
     *
     * @return bool whether they are back on
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function putDisksBack(Deployment $deployment): bool
    {
        $plan = RestorePlan::fromArray($deployment->context['restore']);

        try {
            if ($plan->slotsToDetach() !== []) {
                $this->guest->reattach($deployment->server, $plan);
            }

            return true;
        } catch (Throwable $e) {
            // Tried again once the node answers.
            if ($this->isUnanswered($e)) {
                throw $e;
            }

            report($e);

            return false;
        }
    }

    /**
     * A restore that was given up before Proxmox changed anything. A server that had already shut
     * down for it starts again.
     *
     * @param  bool  $keepsPlan  for the next restore, which then finds the disks that are still off
     */
    public function abandon(Deployment $deployment, ?Throwable $exception, bool $keepsPlan = false): void
    {
        $step = $deployment->steps()->where('status', '!=', DeploymentStatus::COMPLETED)->firstOrFail();
        $step->markFailed($exception);

        $deployment->steps()->where('status', DeploymentStatus::PENDING)->delete();
        $lifecycle = $deployment->lifecycleOnFailure();
        $deployment->context = Arr::only($deployment->context ?? [], $keepsPlan ? ['backup', 'restore'] : ['backup']);
        $deployment->fail($lifecycle);

        Audit::record(
            AuditEvent::SERVER_BACKUP_RESTORE_FAILED,
            subject: $deployment->server,
            properties: [
                'backup' => $deployment->context['backup']['name'],
                'error_code' => $step->fresh()?->error_code,
            ],
            actor: SystemActor::instance(),
        );

        if ($step->name !== 'shut-down-vm' && $deployment->should_start_on_completion) {
            rescue(fn () => $this->power->handle($deployment->server, PowerCommand::START));
        }
    }

    /** @param  array<string, mixed>  $guestConfig  nothing when the guest is gone */
    private function plan(Server $server, Backup $backup, BackupContents $contents, array $guestConfig, ?RestorePlan $unfinished): RestorePlan
    {
        $plan = $this->planner->plan($server, $backup, $contents, $guestConfig, $unfinished);
        $this->planner->assertFits($server, $plan);

        // After an unfinished restore the guest can have a backup's firewall, so the one saved
        // before it is the server's. One without a guest has lost its own, and the backup's stays.
        $firewall = $unfinished->firewall ?? ($guestConfig === [] ? null : $this->firewall->capture($server));

        return $firewall === null ? $plan : $plan->withFirewall($firewall);
    }

    private function restore(Deployment $deployment, BackupData $archive, RestorePlan $plan, bool $hasGuest): void
    {
        $server = $deployment->server;

        // The restored disk has the host keys it had when the backup was taken.
        $server->update(['host_keys' => null, 'host_keys_fetched_at' => null]);
        $deployment->update(['context' => [...$deployment->context, 'restore' => $plan->toArray()]]);

        /** @var DeploymentStep $step */
        $step = $deployment->steps()->where('name', 'restore-backup')->firstOrFail();
        $step->markRunning();
        $step->update(['task_upid' => $hasGuest ? $this->start($deployment, $archive, $plan) : $this->startNew($deployment, $archive)]);

        $this->follow($deployment);
    }

    /**
     * Asks Proxmox to restore the archive.
     *
     * @return ?string its UPID, or null when no answer came, and {@see self::findTask()} has to find
     *                 out whether it started
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function request(Deployment $deployment, BackupData $archive, bool $isReplacing): ?string
    {
        $context = $deployment->context;
        // Kept before it is sent, so that a worker killed right after doesn't ask again.
        $deployment->update(['context' => [...$context, 'restore_requested_at' => now()->getTimestamp()]]);

        try {
            return $this->proxmoxClient->setServer($deployment->server)->restore($archive->volumeId, $isReplacing);
        } catch (Throwable $e) {
            if ($this->isUnanswered($e)) {
                report($e);

                return null;
            }

            $deployment->update(['context' => $context]);

            throw $e;
        }
    }

    /** Whether a request may have reached Proxmox without its answer reaching the panel. */
    private function isUnanswered(Throwable $e): bool
    {
        return match (true) {
            // Never sent.
            $e instanceof AgentUnavailableException => false,
            $e instanceof ConnectionException => true,
            // The panel's or Anchor's token was refused, and so was the request.
            $e instanceof RequestException => $e->isUnanswered() && $e->response->status() !== 401,
            default => false,
        };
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
            throw RefusedException::conflict(
                'server_busy',
                __("This server is busy or suspended, so a backup can't be restored right now."),
            );
        }

        // The backup would make a second VM on the node the server left, and the one with its data
        // would be forgotten on the other.
        if (UnfinishedMigrationService::isSwitchPending($server)) {
            throw RefusedException::conflict(
                'migration_unfinished',
                __("This server's last migration isn't finished, so a backup can't be restored right now."),
            );
        }
    }

    /** The archive as the server's own node reads it, which is where Proxmox restores from. */
    private function archive(Server $server, Backup $backup): BackupData
    {
        $location = $this->archives->locateOn($server->node, $backup);

        if ($location !== null) {
            return $location->archive;
        }

        try {
            $isElsewhere = $this->archives->locate($backup) !== null;
        } catch (BackupStorageUnavailableException) {
            // Not on this node either way.
            $isElsewhere = true;
        }

        throw $isElsewhere ? BackupArchiveMissingException::elsewhere() : BackupArchiveMissingException::gone();
    }

    /**
     * The VM's config in the archive. Without it nobody can tell whose VM would be restored.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function archivedConfig(Server $server, BackupData $archive, bool $canSeeReason): string
    {
        try {
            $config = $this->proxmoxClient->setServer($server)->getArchivedConfig($archive->volumeId);
        } catch (RequestException $e) {
            // missing key - manifest was created with key e3:34:f9:28:d2:b0:5f:bb
            if (preg_match($archive->encrypted === null ? '/missing key/i' : '/\bkey\b/i', $e->getMessage()) === 1) {
                throw new BackupKeyMissingException;
            }

            if (FailureCause::classify($e->getMessage()) === FailureCause::VolumeMissing
                || preg_match('/no such (volume|file)|unable to (open|find)|does not exist/i', $e->getMessage()) === 1) {
                throw BackupArchiveMissingException::gone();
            }

            // The node or its Proxmox doesn't answer, which says nothing about the backup.
            if ($e->isUnanswered()) {
                throw $e;
            }

            throw $this->unreadable($canSeeReason ? $e->getMessage() : null, $e);
        }

        return trim($config) === '' ? throw $this->unreadable($canSeeReason ? __('it has no VM configuration') : null) : $config;
    }

    private function unreadable(?string $reason, ?Throwable $previous = null): RefusedException
    {
        return RefusedException::conflict(
            'backup_unreadable',
            $reason === null
                ? __("Convoy couldn't read which VM this backup is of, so it wasn't restored. An administrator can see why when they restore it.")
                : __("Convoy couldn't read which VM this backup is of, so it wasn't restored: :reason", ['reason' => $reason]),
            $previous,
        );
    }

    private function contents(string $config): BackupContents
    {
        $contents = BackupContents::fromConfig($config);

        if ($contents->disks === [] || $contents->bootSlot === null) {
            throw RefusedException::conflict('backup_has_no_disks', __("This backup has no disks to restore. The server wasn't changed."));
        }

        return $contents;
    }

    /**
     * Detaches what the restore would delete, then starts it. If it doesn't start, the disks go
     * straight back.
     *
     * @return ?string see {@see self::request()}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function start(Deployment $deployment, BackupData $archive, RestorePlan $plan): ?string
    {
        $server = $deployment->server;

        try {
            $this->guest->detach($server, $plan);

            return $this->request($deployment, $archive, isReplacing: true);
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
     * Starts a restore for a server whose guest is gone.
     *
     * @return ?string see {@see self::request()}
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function startNew(Deployment $deployment, BackupData $archive): ?string
    {
        try {
            return $this->request($deployment, $archive, isReplacing: false);
        } catch (RequestException $e) {
            // unable to restore VM 100 - VM 100 already exists on node 'pve'
            if (preg_match('/\b(?:VM|CT) \d+ already exists\b/', $e->getMessage()) === 1) {
                throw RefusedException::conflict(
                    'vmid_in_use',
                    __("Something else in Proxmox has this server's VM number (:vmid), so the backup wasn't restored. An administrator has to look at it.", ['vmid' => $deployment->server->vmid]),
                );
            }

            throw $e;
        }
    }

    /**
     * The plan of the last restore, when what it had to do afterwards wasn't done. A rebuild
     * since then makes it moot.
     */
    private function unfinished(Server $server, ?Deployment $current = null): ?RestorePlan
    {
        $last = $server->deployments()->whereKeyNot($current?->id)->latest('id')->first();

        return $last?->type === DeploymentType::RESTORE && isset($last->context['restore'])
            ? RestorePlan::fromArray($last->context['restore'])
            : null;
    }
}
