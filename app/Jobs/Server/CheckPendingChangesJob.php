<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\PendingRestartService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Whether a server has restarted since something was changed on it that waits for that.
 */
class CheckPendingChangesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        #[WithoutRelations]
        public Server $server
    ) {}

    public function middleware(): array
    {
        return [
            // Asking a Windows guest runs a command in it.
            new SkipWhileNodeChangesPaused,
            new LeaveReplacedGuest,
            new SkipIfNodeIsDown($this->server->node),
            (new ExpiringWithoutOverlapping((string) $this->server->id, $this->timeout))->dontRelease(),
        ];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(ProxmoxServerClient $client, PendingRestartService $pendingRestart): void
    {
        // Reading the state takes off what a restart of the VM applied.
        $client->setServer($this->server)->getState();

        $pendingRestart->checkGuest($this->server);
    }
}
