<?php

namespace App\Jobs\Server;

use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Models\Deployment;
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

        // `qm migrate` has no transfer, and is only undone by this job when it
        // stopped the guest.
        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);

        try {
            // Also when the server is being rebuilt by now: the lock would fail that.
            if ($transfer !== null && CutOffExportService::mayHaveLeftSomething($transfer) && ! $cutOff->isCleared($transfer)) {
                $this->release(now()->addSeconds(10));

                return;
            }

            // Whether it runs is somebody else's to say once the server was built again.
            if ($server->deployments()->where('id', '>', $deployment->id)->exists()) {
                return;
            }

            if ($transfer !== null) {
                $onboot->giveBack($transfer);
            }

            if ($transfer?->was_running === false) {
                return;
            }

            // Suspended during the move, which had stopped it: it stays off until that is lifted.
            if ($server->isSuspended()) {
                $server->update(['is_started_on_unsuspend' => true]);

                return;
            }

            if ($client->setServer($server)->getState()->powerState !== PowerState::STOPPED) {
                return;
            }

            ReadGuestStateJob::afterCommand($server, $power->setServer($server)->send(PowerCommand::START));
        } catch (RequestException $exception) {
            if (TransientFailure::is($exception)) {
                throw $exception;
            }

            $this->fail($exception);
        }
    }
}
