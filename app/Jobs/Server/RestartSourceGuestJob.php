<?php

namespace App\Jobs\Server;

use App\Enums\Server\CutOffExport;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Models\Deployment;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\CutOffExportService;
use App\Services\Servers\MigrationOnbootService;
use App\Support\Jobs\TransientFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/**
 * Puts a guest back the way it was after a migration failed: free of an export
 * that was cut off, running if it was, and starting with its node if it did.
 *
 * Retried for a day, because what failed the migration is often the node not
 * answering, and that takes the restart down with it.
 */
class RestartSourceGuestJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Until a start that did nothing is tried again. */
    private const SECONDS_AFTER_START = 300;

    public function __construct(
        public int $deploymentId,
        public int $sourceNodeId,
    ) {}

    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 300];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new LeaveReplacedGuest];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        ProxmoxServerClient $client,
        ProxmoxPowerClient $power,
        MigrationOnbootService $onboot,
        CutOffExportService $cutOff,
    ): void {
        $deployment = Deployment::find($this->deploymentId);
        $server = $deployment?->server;

        if ($server === null || $server->node_id !== $this->sourceNodeId) {
            return;
        }

        // `qm migrate` has no transfer.
        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);

        // Whether it runs is somebody else's to say once the server was built again.
        $isRebuilt = $server->deployments()->where('id', '>', $deployment->id)->exists();

        try {
            // Also when the server is being rebuilt by now: the lock would fail that.
            $left = $transfer !== null && CutOffExportService::mayHaveLeftSomething($transfer)
                ? $cutOff->clear($transfer)
                : CutOffExport::CLEARED;

            if ($left !== CutOffExport::CLEARED) {
                // It runs again, so it isn't started once more if its owner has shut it down by the
                // time the lock is gone.
                if ($left === CutOffExport::RUNNING && $transfer->was_running) {
                    $transfer->update(['was_running' => false]);
                }

                // The lock can stay for hours, and doesn't keep the guest from running.
                $isStarted = $left === CutOffExport::PAUSED && ! $isRebuilt
                    && $this->start($server, $deployment, $transfer, $client, $power);

                $this->release(now()->addSeconds($isStarted ? self::SECONDS_AFTER_START : 10));

                return;
            }

            if ($isRebuilt) {
                return;
            }

            $onboot->giveBack($deployment);

            $this->start($server, $deployment, $transfer, $client, $power);
        } catch (RequestException $exception) {
            if (TransientFailure::is($exception)) {
                throw $exception;
            }

            $this->fail($exception);
        }
    }

    /**
     * Whether it was started: only if the move is what stopped it.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function start(
        Server $server,
        Deployment $deployment,
        ?ServerMigrationTransfer $transfer,
        ProxmoxServerClient $client,
        ProxmoxPowerClient $power,
    ): bool {
        $wasRunning = $transfer->was_running ?? $deployment->steps()->where('name', 'stop-vm')->exists();

        if (! $wasRunning) {
            return false;
        }

        // Suspended during the move, which had stopped it: it stays off until that is lifted.
        if ($server->isSuspended()) {
            $server->update(['is_started_on_unsuspend' => true]);

            return false;
        }

        if ($client->setServer($server)->getState()->powerState !== PowerState::STOPPED) {
            return false;
        }

        ReadGuestStateJob::afterCommand($server, $power->setServer($server)->send(PowerCommand::START));

        return true;
    }
}
