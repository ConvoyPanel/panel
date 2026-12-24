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
 * Starts a guest again after the migration that stopped it failed, and lets it
 * start with its node again.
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

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    /** @return list<object> */
    public function middleware(): array
    {
        return [new LeaveReplacedGuest];
    }

    public function handle(ProxmoxServerClient $client, ProxmoxPowerClient $power, MigrationOnbootService $onboot): void
    {
        $deployment = Deployment::find($this->deploymentId);
        $server = $deployment?->server;

        // The guest is somebody else's to change once anything has happened to
        // the server since: it moved or was built again.
        if (
            $server === null
            || $server->node_id !== $this->sourceNodeId
            || $server->deployments()->where('id', '>', $deployment->id)->exists()
        ) {
            return;
        }

        // `qm migrate` has no transfer, and is only undone by this job when it
        // stopped the guest.
        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);

        try {
            if ($transfer !== null) {
                $onboot->giveBack($transfer);
            }

            if ($transfer?->was_running === false || $server->isSuspended()) {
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
