<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Models\Server;
use App\Services\Servers\PendingNetworkService;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;

class SyncNetworkSettingsJob implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        #[WithoutRelations]
        public Server $server
    ) {}

    public function middleware(): array
    {
        return [
            new SkipIfBatchCancelled,
            new LeaveReplacedGuest,
            new ExpiringWithoutOverlapping((string) $this->server->id, $this->timeout),
        ];
    }

    /**
     * @throws RequestException
     */
    public function handle(ServerNetworkService $service, PendingNetworkService $pending): void
    {
        $service->syncSettings($this->server);

        // A move that failed left more to do than its network.
        $pending->write($this->server);
    }
}
