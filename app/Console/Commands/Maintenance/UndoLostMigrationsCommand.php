<?php

namespace App\Console\Commands\Maintenance;

use App\Enums\Server\DeploymentType;
use App\Jobs\Server\UndoLostMigrationJob;
use App\Models\Deployment;
use App\Support\Jobs\DeploymentPulse;
use Illuminate\Console\Command;

class UndoLostMigrationsCommand extends Command
{
    /** A migration this young may still be waiting for its first job. */
    private const MINUTES = 15;

    protected $signature = 'maintenance:undo-lost-migrations';

    protected $description = 'Undo migrations whose background job was lost.';

    public function handle(): void
    {
        Deployment::query()
            ->nonCompleted()
            ->where('type', DeploymentType::MIGRATE)
            ->where('requested_at', '<=', now()->subMinutes(self::MINUTES))
            ->pluck('id')
            ->reject(fn (int $id): bool => DeploymentPulse::isBeating($id))
            ->each(function (int $id) {
                $this->warn("Undoing migration {$id}, which has no job anymore.");

                UndoLostMigrationJob::dispatch($id);
            });
    }
}
