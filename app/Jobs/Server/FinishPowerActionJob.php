<?php

namespace App\Jobs\Server;

use App\Enums\Server\PowerState;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Node\NoQuorumException;
use App\Exceptions\Http\Server\PowerActionInProgressException;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\Power\ServerPowerLockService;
use App\Services\Servers\SendServerPowerCommand;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Sees a shutdown, a restart or a forced restart through when nobody has the server's page open,
 * which is what settles a power action otherwise.
 *
 * It also starts the guest where Proxmox doesn't. When a restart's five minutes run out, Proxmox
 * stops waiting and forgets that the guest was to come back, while the guest may go on shutting
 * down. And a forced restart is a stop, with the start sent from here.
 *
 * Any later power command ends the restart, and this job with it.
 */
class FinishPowerActionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    /** Seconds between two looks at a guest that is about to stop or start. */
    private const POLL_SECONDS = 3;

    public function __construct(public int $serverId, public string $requestedAt) {}

    public function retryUntil(): Carbon
    {
        return now()->addSeconds(ProxmoxPowerClient::SHUTDOWN_TIMEOUT + ServerPowerLockService::RESTART_KEPT_SECONDS + 60);
    }

    public function handle(
        ServerPowerLockService $lock,
        ProxmoxServerClient $client,
        SendServerPowerCommand $power,
    ): void {
        $server = Server::query()->find($this->serverId);

        if (! $server) {
            return;
        }

        // The move starts a guest it found running. One it found off, in the middle of the restart,
        // is started here afterwards.
        if ($server->lifecycle === ServerLifecycle::MIGRATING) {
            if (($lock->unfinishedRestart($server)['requested_at'] ?? null) === $this->requestedAt) {
                $this->release($this->patience());
            }

            return;
        }

        try {
            $state = $client->setServer($server)->getState();
            $pending = $lock->resolve($server, $state);
            $restart = $lock->unfinishedRestart($server);

            $isStarted = $state->powerState === PowerState::RUNNING && $state->uptime < $this->secondsSinceRequest();

            if ($restart === null || $restart['requested_at'] !== $this->requestedAt) {
                // Only the shutdown's own task to wait for.
                if ($pending?->requestedAt === $this->requestedAt) {
                    $this->release(self::POLL_SECONDS);
                }

                return;
            }

            // Started by someone else since, in Proxmox say.
            if ($pending === null && $isStarted) {
                $lock->markSucceeded($restart['entry'] ?? null);
                $lock->forgetRestart($server);

                return;
            }

            $isStartDue = $state->powerState === PowerState::STOPPED
                && ! ($restart['is_starting'] ?? false)
                && ($pending === null || $lock->isStartedAfter($server));

            if ($isStartDue) {
                $power->startAgain($server);
            }

            $this->release($pending === null ? $this->patience() : self::POLL_SECONDS);
        } catch (RequestException|ConnectionException|NoQuorumException|PowerActionInProgressException) {
            $this->release($this->patience());
        } catch (HttpException $e) {
            // Suspended, being restored, not its VM anymore or refused by Proxmox: it stays off.
            Log::info('Did not start a server again after its restart.', [
                'server_id' => $server->id,
                'message' => $e->getMessage(),
            ]);

            $lock->forgetRestart($server);
        }
    }

    private function secondsSinceRequest(): int
    {
        return (int) Carbon::parse($this->requestedAt)->diffInSeconds(now(), absolute: true);
    }

    /** Seconds until the next look at a guest that takes its time. */
    private function patience(): int
    {
        return $this->secondsSinceRequest() < 900 ? 10 : 30;
    }
}
