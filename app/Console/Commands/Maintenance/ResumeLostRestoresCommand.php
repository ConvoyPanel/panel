<?php

namespace App\Console\Commands\Maintenance;

use App\Enums\Server\DeploymentType;
use App\Enums\Server\ServerLifecycle;
use App\Models\Deployment;
use App\Services\Backups\RestoreFromBackupService;
use Illuminate\Console\Command;

/**
 * Takes restores on again whose job was lost, such as after Redis lost its queue. The jobs of a
 * restore are unique, so this does nothing for one that still has its job.
 */
class ResumeLostRestoresCommand extends Command
{
    /** How long the start at the end may take, whose job isn't unique. */
    private const START_MINUTES = 15;

    protected $signature = 'maintenance:resume-lost-restores';

    protected $description = 'Take unfinished restores on again whose background job was lost.';

    public function handle(RestoreFromBackupService $restore): void
    {
        Deployment::query()
            ->nonCompleted()
            ->where('type', DeploymentType::RESTORE)
            ->where('started_at', '<=', now()->subMinutes(5))
            ->whereRelation('server', 'lifecycle', ServerLifecycle::RESTORING_BACKUP)
            ->whereDoesntHave('steps', fn ($steps) => $steps
                ->where('name', 'apply-settings')
                ->where('completed_at', '>', now()->subMinutes(self::START_MINUTES)))
            ->each(fn (Deployment $deployment) => $restore->follow($deployment));
    }
}
