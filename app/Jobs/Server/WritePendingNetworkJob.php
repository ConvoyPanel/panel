<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Models\DeploymentStep;
use App\Services\Servers\PendingNetworkService;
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

use function now;

/**
 * Owns the `rebind-network` step of a migration that goes on after
 * {@see CommitServerMigrationJob} moved the server and couldn't write its network.
 */
class WritePendingNetworkJob implements ShouldQueue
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
    public function handle(PendingNetworkService $network): void
    {
        $this->step->markRunning();
        $network->write($this->step->deployment->server);
        $this->step->markCompleted();
    }
}
