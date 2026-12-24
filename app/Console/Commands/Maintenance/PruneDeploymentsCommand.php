<?php

namespace App\Console\Commands\Maintenance;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\FailureCause;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Models\Address;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Servers\AnchorMigrationRollbackService;
use Illuminate\Console\Command;

class PruneDeploymentsCommand extends Command
{
    protected $signature = 'maintenance:prune-deployments {--retention-period=} {--stuck-age=}';

    protected $description = 'Mark stuck deployments as failed and prune old deployments.';

    public function handle(AnchorMigrationRollbackService $rollback): void
    {
        $this->rollBackStuckMigrations($rollback);
        $this->markStuckDeploymentsAsFailed();
        $this->releaseLeakedAddresses();
        $this->pruneOldDeployments();
    }

    /** Minutes, or null when marking stuck deployments is turned off. */
    private function stuckAge(): ?int
    {
        $stuckAge = $this->option('stuck-age') ?? config('deployments.stuck_age', 1440);

        return $stuckAge && is_numeric($stuckAge) ? (int) $stuckAge : null;
    }

    /**
     * Undo a migration whose jobs are gone, such as after Redis lost its
     * queue: its chain can't do it, and while the server is migrating it can't
     * be deleted or moved. Deployments that never started count here too,
     * because every other way out of that state is refused.
     */
    private function rollBackStuckMigrations(AnchorMigrationRollbackService $rollback): void
    {
        if (($stuckAge = $this->stuckAge()) === null) {
            return;
        }

        $servers = Server::query()->where('lifecycle', ServerLifecycle::MIGRATING)->get();

        foreach ($servers as $server) {
            $deployment = $server->deployments()->where('type', DeploymentType::MIGRATE)->latest('id')->first();

            if ($deployment !== null && now()->subMinutes($stuckAge)->lt($deployment->started_at ?? $deployment->requested_at)) {
                continue;
            }

            $this->warn("Giving up on the migration of server {$server->uuid}.");

            $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment?->id);

            if ($transfer?->isPastPointOfNoReturn() === false) {
                $rollback->rollback($transfer);
            } elseif ($transfer !== null && ! $transfer->isCommitted()) {
                $transfer->flagSourceForReview();
            }

            // Its running steps are closed with the rest, below.
            if ($deployment?->status === DeploymentStatus::PENDING) {
                $deployment->update(['status' => DeploymentStatus::FAILED, 'completed_at' => now()]);
            }

            $server->update(['lifecycle' => ServerLifecycle::MIGRATION_FAILED]);
        }
    }

    private function releaseLeakedAddresses(): void
    {
        $released = Address::releaseMigrationReservation(Address::query()->leakedByMigration()->pluck('id')->all());

        if ($released > 0) {
            $this->info("Released {$released} addresses left reserved by finished migrations.");
        }
    }

    private function markStuckDeploymentsAsFailed(): void
    {
        if (($stuckAge = $this->stuckAge()) === null) {
            return;
        }

        $threshold = now()->subMinutes($stuckAge);

        // Measure staleness from when the deployment actually started running,
        // not when it was requested — a queue backlog should not trip the
        // timeout before the work has had a chance to begin. Older rows without
        // a started_at fall back to requested_at.
        $stuckDeploymentsQuery = Deployment::query()
            ->where('status', DeploymentStatus::RUNNING)
            ->whereRaw('COALESCE(started_at, requested_at) <= ?', [$threshold]);

        $count = $stuckDeploymentsQuery->count();

        if ($count > 0) {
            $this->info("Marking {$count} stuck deployments as failed.");

            $stuckDeploymentsQuery->with('server')->chunkById(100, function ($deployments) {
                $deploymentIds = $deployments->pluck('id')->toArray();
                $serverIds = $deployments->pluck('server_id')->unique()->toArray();

                // Mark running steps as failed
                DeploymentStep::query()
                    ->whereIn('deployment_id', $deploymentIds)
                    ->where('status', DeploymentStatus::RUNNING)
                    ->update([
                        'status' => DeploymentStatus::FAILED,
                        'completed_at' => now(),
                        'error_code' => FailureCause::Timeout->value,
                        'error_message' => 'Deployment timed out.',
                    ]);

                // An install or a deletion takes its server along.
                $deployments
                    ->filter(fn (Deployment $deployment) => in_array(
                        $deployment->server->lifecycle,
                        [ServerLifecycle::INSTALLING, ServerLifecycle::DELETING],
                        true,
                    ))
                    ->each(fn (Deployment $deployment) => $deployment->fail());

                // Mark the other deployments as failed
                Deployment::query()
                    ->whereIn('id', $deploymentIds)
                    ->where('status', DeploymentStatus::RUNNING)
                    ->update([
                        'status' => DeploymentStatus::FAILED,
                        'completed_at' => now(),
                    ]);

                // One whose backup was restored but whose settings weren't
                // applied has the backup's network, and must not start.
                Server::query()
                    ->whereIn('id', $serverIds)
                    ->where('lifecycle', ServerLifecycle::RESTORING_BACKUP)
                    ->whereHas('deployments', fn ($query) => $query
                        ->whereIn('id', $deploymentIds)
                        ->whereHas('steps', fn ($steps) => $steps
                            ->where('name', 'restore-backup')
                            ->where('status', DeploymentStatus::COMPLETED))
                        ->whereHas('steps', fn ($steps) => $steps
                            ->where('name', 'apply-settings')
                            ->where('status', '!=', DeploymentStatus::COMPLETED)))
                    ->get()
                    ->each(fn (Server $server) => $server->raiseFlag(ServerFlagReason::RESTORE_INCOMPLETE, []));

                // A restore that never reported back has failed like any
                // other, and the server is ready to be restored again.
                Server::query()
                    ->whereIn('id', $serverIds)
                    ->where('lifecycle', ServerLifecycle::RESTORING_BACKUP)
                    ->update([
                        'lifecycle' => ServerLifecycle::READY,
                    ]);
            });
        } else {
            $this->info('No stuck deployments found.');
        }
    }

    private function pruneOldDeployments(): void
    {
        $retentionPeriod = $this->option('retention-period') ?? config('deployments.retention_period', 90);

        if (! $retentionPeriod || ! is_numeric($retentionPeriod)) {
            return;
        }

        $retentionPeriod = (int) $retentionPeriod;
        $threshold = now()->subDays($retentionPeriod);

        $query = Deployment::query()
            ->where('requested_at', '<=', $threshold);

        $count = $query->count();

        if ($count > 0) {
            $this->warn("Pruning {$count} deployments older than {$retentionPeriod} days.");
            $query->delete();
        } else {
            $this->info('No old deployments to prune.');
        }
    }
}
