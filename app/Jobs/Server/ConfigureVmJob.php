<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\StopWithDeletion;
use App\Models\DeploymentStep;
use App\Services\Servers\VmSyncService;
use App\Traits\Jobs\FailsWithStep;
use App\Traits\Jobs\WaitsOutNodeFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;

class ConfigureVmJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, InteractsWithQueue, Queueable, SerializesModels, WaitsOutNodeFailures;

    /**
     * A configure pass is a handful of Proxmox writes, but two of them wait for
     * a task: the primary disk's grow, retried once if the node times out on it,
     * is worth up to 70s, and allocating the other disks another 60s.
     */
    public int $timeout = 180;

    /**
     * A write Proxmox refused because something else holds the guest's config
     * clears up in seconds, not at once.
     */
    public int $backoff = 5;

    /**
     * The nameservers a rebuilt server had, or none for its pool's or node's.
     *
     * Not promoted, so a payload queued before this existed reads the default
     * rather than an uninitialized property (see QueuedJobSignatures).
     *
     * @var list<string>
     */
    public array $nameservers = [];

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        array $nameservers = [],
    ) {
        $this->nameservers = $nameservers;
    }

    public function middleware(): array
    {
        return [
            new SkipIfBatchCancelled,
            new StopWithDeletion,
            $this->waitsOutNodeFailures(),
            new ExpiringWithoutOverlapping((string) $this->step->deployment->server_id, $this->timeout),
        ];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(VmSyncService $service): void
    {
        $this->step->run(
            // Only a build queues this step, so the guest is always fresh from its image.
            fn () => $service->handle($this->step->deployment->server, freshGuest: true, nameservers: $this->nameservers),
        );
    }
}
