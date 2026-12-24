<?php

namespace App\Jobs\Server;

use App\Jobs\Middleware\StopWithDeletion;
use App\Models\Deployment;
use App\Services\Servers\ServerImageService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;

/**
 * Runs in a rebuild between deleting the old guest and creating the new one. Until then the
 * server still has its old operating system, and keeps it when the rebuild fails.
 */
class ReplaceImageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $backoff = 5;

    public function __construct(public Deployment $deployment) {}

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithDeletion];
    }

    public function handle(ServerImageService $service): void
    {
        $service->replace($this->deployment);
    }
}
