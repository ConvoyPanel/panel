<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Jobs\Middleware\StopWithDeletion;
use App\Models\DeploymentStep;
use App\Services\Servers\ServerAuthService;
use App\Traits\Jobs\FailsWithStep;
use App\Traits\Jobs\WaitsOutNodeFailures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;

class UpdatePasswordJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, InteractsWithQueue, Queueable, SerializesModels, WaitsOutNodeFailures;

    public int $timeout = 30;

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        public string $password,
    ) {}

    public function middleware(): array
    {
        return [
            new SkipIfBatchCancelled,
            new StopWithDeletion,
            $this->waitsOutNodeFailures(),
            new ExpiringWithoutOverlapping(
                (string) $this->step->deployment->server->id,
                $this->timeout,
            ),
        ];
    }

    public function handle(ServerAuthService $service): void
    {
        $this->step->run(
            fn () => $service->storePassword($this->step->deployment->server, $this->password),
        );
    }
}
