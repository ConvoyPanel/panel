<?php

namespace App\Jobs\Server;

use App\Enums\Activity\TaskExitStatus;
use App\Enums\Activity\TaskStatus;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Models\DeploymentStep;
use App\Models\Node;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Services\Servers\MediaEjectService;
use App\Services\Servers\MigrationOnbootService;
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
use RuntimeException;

use function now;

/**
 * Owns the `migrate-vm` step: issues the migrate exactly once and polls that
 * task to completion, releasing itself between checks.
 *
 * The task runs on the *source* node and has to be polled there. `servers`
 * still points at the source for the whole of this step; the rebind is the next
 * step's job and happens only once this one succeeds. That ordering is the
 * point: a guest that half-moved is described by a row that still says where it
 * was, and the placement reconciler will correct it on the next poll either way.
 */
class MigrateVmJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Declared here so that a job queued by an older version of the panel has it.
     *
     * @var array<string, string> the storages whose disks go to one of another name
     */
    public array $storageMap = [];

    /**
     * Terabytes of local disk take most of a day at 1 Gbit/s. Giving up while
     * Proxmox still copies would release the addresses the server is about to
     * need. A node that stops answering is given up on much sooner, below.
     */
    public function retryUntil(): Carbon
    {
        return now()->addDay();
    }

    public function middleware(): array
    {
        return [
            new SkipIfBatchCancelled,
            new StopWithMigration,
            // Longer once Proxmox has the task: the guest may still be moving
            // while the panel can't see it.
            new GiveUpOnFailure(minutes: $this->step->task_upid === null ? 10 : 30),
        ];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        public int $targetNodeId,
        public bool $online,
        array $storageMap = [],
    ) {
        $this->storageMap = $storageMap;
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        ProxmoxMigrationClient $migration,
        ProxmoxActivityClient $activity,
        MediaEjectService $media,
        MigrationOnbootService $onboot,
    ): void {
        $server = $this->step->deployment->server;
        $target = Node::findOrFail($this->targetNodeId);
        $source = $server->node;

        $this->step->kickOnce(function () use ($migration, $media, $onboot, $server, $target) {
            if ($this->step->deployment->context['move']['changes_network'] ?? false) {
                $onboot->hold($this->step->deployment);
            }

            // Proxmox moves no guest with an ISO that only this node has.
            $local = $migration->setServer($server)->getPreconditions()->localMedia();

            if ($local !== []) {
                $media->eject($server, $local);
            }

            return $migration->setServer($server)->migrate($target->name, $this->online, $this->storageMap);
        });

        $upid = $this->step->task_upid;

        if ($upid === null) {
            throw new RuntimeException('Proxmox accepted the migration but returned no task to follow.');
        }

        $task = $activity->setServer($server)->setNode($source)->getStatus($upid);

        if ($task->status === TaskStatus::RUNNING) {
            $this->release(now()->addSecond());

            return;
        }

        // OK and WARNINGS are both successful exits; anything else is a raw
        // message from PVE, which is the most useful thing to show the operator.
        if (! $task->exitStatus instanceof TaskExitStatus) {
            throw new RuntimeException(sprintf(
                'Proxmox could not migrate this guest to %s: %s',
                $target->name,
                $task->exitStatus ?? 'the task failed without a reason.',
            ));
        }

        $this->step->markCompleted();
    }
}
