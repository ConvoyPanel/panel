<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\StopWithDeletion;
use App\Models\Deployment;
use App\Services\Servers\ServerReadyNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;

/**
 * The end of an install: the server is ready.
 *
 * A job rather than a closure in the chain because a closure gets one try. A worker that was
 * killed right here would leave a finished server as a failed install.
 */
class CompleteDeploymentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $backoff = 5;

    /**
     * @param  bool  $notifiesOwner  Whether the owner may get the "server is ready" email. Not for
     *                               an install they started themselves.
     */
    public function __construct(
        public Deployment $deployment,
        public bool $notifiesOwner = false,
    ) {}

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithDeletion];
    }

    public function handle(ServerReadyNotifier $notifier): void
    {
        if ($this->deployment->status->isTerminal()) {
            return;
        }

        // Only a failed install is started again with the settings of this one.
        $this->deployment->context = Arr::only($this->deployment->context ?? [], ['backup']) ?: null;
        $this->deployment->complete();

        // The guest's network card is made without its speed limit.
        SyncServerRateLimitJob::dispatch($this->deployment->server);

        // After the commit, so the email never announces a server the UI still shows as
        // installing.
        if ($this->notifiesOwner) {
            $notifier->deploymentCompleted($this->deployment);
        }
    }
}
