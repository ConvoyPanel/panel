<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\RefusedException;
use App\Exceptions\Http\Server\ServerUnavailableException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Server\FinishMigrationJob;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;

/**
 * Migrations that stopped after the server was on its new node for good. They can't be undone, so
 * what is left of them is tried again.
 *
 * Convoy does that by itself while a node doesn't answer ({@see FinishMigrationJob}). This is for
 * after it has given up.
 */
class UnfinishedMigrationService
{
    /** The steps that are left then. */
    private const STEPS = ['rebind-network', 'start-vm'];

    public function __construct(private ConnectionInterface $connection) {}

    /**
     * Whether the guest is only on its new node, or may be. Without a record of where that is, an
     * older version of the panel started the migration. Once the server is on that node too, that
     * doesn't matter.
     */
    public static function isPastPointOfNoReturn(Deployment $deployment): bool
    {
        if (self::isNetworkPending($deployment)) {
            return true;
        }

        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);

        return $transfer !== null
            ? $transfer->disposition !== null && $transfer->isPastPointOfNoReturn()
            : isset($deployment->context['move'])
                && $deployment->steps()->where('name', 'migrate-vm')->where('status', DeploymentStatus::COMPLETED)->exists();
    }

    /** Whether the migration moved the server, and only has to write its network and start it. */
    public static function isNetworkPending(Deployment $deployment): bool
    {
        return ($deployment->server->pending_network['deployment_id'] ?? null) === $deployment->id;
    }

    /**
     * Whether the server's guest is on another node than Convoy has it on, because its last
     * migration couldn't switch it over. There is nothing to go back to, so only finishing the
     * migration helps, and until then the guest has the network of the node it left.
     */
    public static function isSwitchPending(Server $server): bool
    {
        if ($server->lifecycle !== ServerLifecycle::MIGRATION_FAILED || $server->isNetworkPending()) {
            return false;
        }

        $deployment = $server->deployments()->latest('id')->first();

        return $deployment !== null
            && self::isResumable($deployment)
            && self::stepsLeft($deployment)->contains('name', 'rebind-network');
    }

    /** Whether the server's guest would start with the network of a node it isn't on anymore. */
    public static function mustStayOff(Server $server): bool
    {
        return $server->isNetworkPending() || self::isSwitchPending($server);
    }

    /** Whether a migration failed with steps left that can be tried again. */
    public static function isResumable(Deployment $deployment): bool
    {
        if ($deployment->type !== DeploymentType::MIGRATE || $deployment->status !== DeploymentStatus::FAILED) {
            return false;
        }

        $server = $deployment->server;

        // Dismissed, only a server that can't be started without it has something to go back to.
        $isOpen = $server->isNetworkPending()
            ? self::isNetworkPending($deployment)
            : $server->lifecycle === ServerLifecycle::MIGRATION_FAILED;

        return $isOpen
            && self::isPastPointOfNoReturn($deployment)
            && self::stepsLeft($deployment)->isNotEmpty();
    }

    /**
     * @throws RefusedException when the server has no such migration
     * @throws ServerUnavailableException while something else is done to the server
     */
    public function resume(Server $server): Deployment
    {
        return $this->connection->transaction(function () use ($server) {
            $locked = Server::query()->lockForUpdate()->findOrFail($server->id);
            $deployment = $locked->isNetworkPending()
                ? Deployment::find($locked->pending_network['deployment_id'])
                : $locked->deployments()->latest('id')->first();

            if ($locked->lifecycle->isBusy()) {
                throw new ServerUnavailableException($locked, isForSuspension: false);
            }

            if ($deployment === null || ! $locked->lifecycle->isReady() || ! self::isResumable($deployment)) {
                throw RefusedException::conflict('nothing_to_resume', __('This server has no migration with steps left to try again.'));
            }

            foreach (self::stepsLeft($deployment) as $step) {
                // A start that failed is sent again, and each step gets the whole time to work in.
                $step->update(['task_upid' => null]);
                $step->reopen();
                GiveUpOnFailure::forget($step);
            }

            $deployment->update(['status' => DeploymentStatus::RUNNING, 'started_at' => now(), 'completed_at' => null]);
            $server->update(['lifecycle' => ServerLifecycle::MIGRATING]);

            DeploymentPulse::beat($deployment->id);
            FinishMigrationJob::dispatch($deployment->id)->afterCommit();

            return $deployment;
        });
    }

    /**
     * Takes a server whose migration failed out of the failed ones, once an administrator has dealt
     * with it.
     *
     * @throws RefusedException when it has none, or its VM isn't where Convoy has the server
     */
    public function dismiss(Server $server): void
    {
        $this->connection->transaction(function () use ($server): void {
            // Somebody else may be trying its last steps again.
            $locked = Server::query()->lockForUpdate()->findOrFail($server->id);

            if ($locked->lifecycle !== ServerLifecycle::MIGRATION_FAILED) {
                throw RefusedException::conflict('no_failed_migration', __('This server has no failed migration to dismiss.'));
            }

            if (self::isSwitchPending($locked)) {
                throw RefusedException::conflict('migration_unfinished', __("This server's VM is on its new node already. Try the remaining steps of the migration again instead."));
            }

            $server->update(['lifecycle' => ServerLifecycle::READY]);
        });
    }

    /** @return Collection<int, DeploymentStep> */
    private static function stepsLeft(Deployment $deployment): Collection
    {
        return $deployment->steps()
            ->whereIn('name', self::STEPS)
            ->where('status', '!=', DeploymentStatus::COMPLETED)
            ->get();
    }
}
