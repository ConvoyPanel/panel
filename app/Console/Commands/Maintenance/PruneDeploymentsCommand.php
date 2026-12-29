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
use App\Services\Servers\LostMigrationService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class PruneDeploymentsCommand extends Command
{
    protected $signature = 'maintenance:prune-deployments {--retention-period=} {--stuck-age=}';

    protected $description = 'Mark stuck deployments as failed and prune old deployments.';

    public function handle(LostMigrationService $migrations): void
    {
        $this->undoStuckMigrations($migrations);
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
     * {@see UndoLostMigrationsCommand} undoes a migration much sooner, once it
     * has no job. This also ends one whose jobs only go around in circles, and
     * frees a server that is migrating without a deployment.
     */
    private function undoStuckMigrations(LostMigrationService $migrations): void
    {
        if (($stuckAge = $this->stuckAge()) === null) {
            return;
        }

        foreach (Server::query()->where('lifecycle', ServerLifecycle::MIGRATING)->get() as $server) {
            $deployment = $server->deployments()->where('type', DeploymentType::MIGRATE)->latest('id')->first();

            if ($deployment !== null && now()->subMinutes($stuckAge)->lt($deployment->started_at ?? $deployment->requested_at)) {
                continue;
            }

            $this->warn("Giving up on the migration of server {$server->uuid}.");

            $migrations->undo($server, $deployment);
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
            // Taken care of above. One that can't be undone goes on.
            ->whereRelation('server', 'lifecycle', '!=', ServerLifecycle::MIGRATING)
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
                    ->filter(fn (Deployment $deployment): bool => in_array(
                        $deployment->server->lifecycle,
                        [ServerLifecycle::INSTALLING, ServerLifecycle::DELETING],
                        true,
                    ))
                    ->each(fn (Deployment $deployment) => $deployment->fail());

                // Once Proxmox was asked for the restore the guest may have the
                // backup's network, and must not start until it has its own.
                Server::query()
                    ->whereIn('id', $serverIds)
                    ->where('lifecycle', ServerLifecycle::RESTORING_BACKUP)
                    ->whereHas('deployments', fn ($query) => $query
                        ->whereIn('id', $deploymentIds)
                        ->where(fn ($query) => $query
                            ->whereNotNull('context->restore_requested_at')
                            ->orWhereHas('steps', fn ($steps) => $steps
                                ->where('name', 'restore-backup')
                                ->whereNotNull('task_upid')))
                        ->whereHas('steps', fn ($steps) => $steps
                            ->where('name', 'apply-settings')
                            ->where('status', '!=', DeploymentStatus::COMPLETED)))
                    ->get()
                    ->each(fn (Server $server) => $server->raiseFlag(ServerFlagReason::RESTORE_INCOMPLETE, []));

                // A restore that never reported back has failed like any other, and the server is
                // ready to be restored again. Each by itself, for its webhook.
                $deployments
                    ->filter(fn (Deployment $deployment): bool => $deployment->server->lifecycle === ServerLifecycle::RESTORING_BACKUP)
                    ->each(fn (Deployment $deployment) => $deployment->fail(ServerLifecycle::READY));

                // Mark the other deployments as failed
                Deployment::query()
                    ->whereIn('id', $deploymentIds)
                    ->where('status', DeploymentStatus::RUNNING)
                    ->update([
                        'status' => DeploymentStatus::FAILED,
                        'completed_at' => now(),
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
            ->where('requested_at', '<=', $threshold)
            // Its last migration is what it can be started with again, and says where its VM is.
            ->whereDoesntHave('server', fn (Builder $server) => $server
                ->whereNotNull('pending_network')
                ->orWhere('lifecycle', ServerLifecycle::MIGRATION_FAILED));

        $count = $query->count();

        if ($count > 0) {
            $this->warn("Pruning {$count} deployments older than {$retentionPeriod} days.");
            $query->delete();
        } else {
            $this->info('No old deployments to prune.');
        }
    }
}
