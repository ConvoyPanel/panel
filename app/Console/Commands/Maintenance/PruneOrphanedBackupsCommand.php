<?php

namespace App\Console\Commands\Maintenance;

use App\Enums\Activity\TaskStatus;
use App\Enums\Server\Backup\BackupErrorCode;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\MonitorBackupJob;
use App\Models\Backup;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use InvalidArgumentException;

class PruneOrphanedBackupsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'maintenance:prune-backups {--prune-age=}';

    /**
     * @var string
     */
    protected $description = 'Marks backups that have not completed in the last "n" minutes, and that Proxmox is not still making, as being failed.';

    /** Nodes that didn't answer, so that each is asked only once. @var array<int, true> */
    private array $silent = [];

    public function handle(ProxmoxActivityClient $activity): void
    {
        $since = $this->option('prune-age') ?? config('backups.prune_age', 360);

        if (! $since || ! is_numeric($since)) {
            throw new InvalidArgumentException('The "--prune-age" argument must be a value greater than 0.');
        }

        $since = (int) $since;
        $threshold = now()->subMinutes($since);

        $this->silent = [];

        $orphaned = Backup::query()
            ->whereNull('completed_at')
            ->where('created_at', '<=', $threshold)
            ->with('server.node')
            ->get()
            ->reject(fn (Backup $backup): bool => $this->mayStillRun($backup, $activity));

        $count = $orphaned->count();

        if (! $count) {
            $this->info('There are no orphaned backups to be marked as failed.');

            return;
        }

        $this->warn("Marking {$count} backups that have not been marked as completed in the last {$since} minutes as failed.");

        // One that has finished since keeps its result. Each by itself, for its webhook.
        Backup::query()
            ->whereKey($orphaned->modelKeys())
            ->whereNull('completed_at')
            ->get()
            ->each(fn (Backup $backup) => $backup->update([
                'error_code' => BackupErrorCode::TIMEOUT,
                'error_message' => 'Backup did not complete in time and was marked as failed.',
                'completed_at' => now(),
            ]));
    }

    /**
     * Whether Proxmox is still at it, which a large disk or a slow storage can take many hours. A
     * node that can't say gets a day to answer, as long as {@see MonitorBackupJob} asks it.
     */
    private function mayStillRun(Backup $backup, ProxmoxActivityClient $activity): bool
    {
        if ($backup->task_upid === null) {
            return false;
        }

        $node = $backup->server->node_id;

        if (! isset($this->silent[$node])) {
            try {
                return $activity->setServer($backup->server)->getStatus($backup->task_upid)->status === TaskStatus::RUNNING;
            } catch (RequestException|ConnectionException $e) {
                if ($e instanceof RequestException && ! $e->isUnanswered()) {
                    return false;
                }

                $this->silent[$node] = true;
            }
        }

        return $backup->created_at->isAfter(now()->subDay());
    }
}
