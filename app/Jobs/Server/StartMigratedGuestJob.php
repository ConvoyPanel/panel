<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Models\DeploymentStep;
use App\Models\ProvisioningRun;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Traits\Jobs\FailsWithStep;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * Owns a migration's `start-vm` step: starts the guest on its new node and
 * waits for Proxmox to say whether it came up.
 *
 * Proxmox accepts a start for a guest that can't run there, because of a bridge
 * or a disk the node doesn't have, and only the task says so. A migration that
 * left the guest off hasn't completed.
 */
class StartMigratedGuestJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, InteractsWithQueue, Queueable, SerializesModels;

    public function retryUntil(): Carbon
    {
        return now()->addMinutes(FinishMigrationJob::PATIENCE_MINUTES + 5);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithMigration, new GiveUpOnFailure(FinishMigrationJob::PATIENCE_MINUTES)];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
    ) {}

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(ProxmoxPowerClient $power, ProxmoxServerClient $client, ProxmoxActivityClient $activity): void
    {
        $server = $this->step->deployment->server;

        // Suspended during the move: it stays off.
        if ($server->isSuspended()) {
            $server->update(['is_started_on_unsuspend' => true]);
            $this->step->markCompleted();

            return;
        }

        $this->step->kickOnce(function () use ($power, $server) {
            $upid = $power->setServer($server)->send(PowerCommand::START);
            ProvisioningRun::startClockFor($server);

            return $upid;
        });

        $upid = $this->step->task_upid;
        $task = $upid === null ? null : $activity->setServer($server)->getStatus($upid);

        if ($task !== null && $task->status === TaskStatus::RUNNING) {
            $this->release(2);

            return;
        }

        // Read either way, so that the lists don't say "Stopped" until the node is polled again.
        $state = $client->setServer($server)->getState();

        // Proxmox also fails the task for a guest that is already running.
        if ($task !== null
            && ! $task->exitStatus instanceof TaskExitStatus
            && $state->powerState === PowerState::STOPPED) {
            throw new RuntimeException(sprintf(
                'The guest was moved to %s, but Proxmox could not start it there: %s',
                $server->node->name,
                $task->exitStatus ?? 'the task failed without a reason.',
            ));
        }

        $this->step->markCompleted();
    }
}
