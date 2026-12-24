<?php

namespace App\Jobs\Server;

use App\Enums\Server\DeploymentType;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Http\Server\GuestIdentityException;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithDeletion;
use App\Models\DeploymentStep;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\MigrationLeftoverService;
use App\Services\Servers\ServerBuildService;
use App\Traits\HandlesProxmoxErrors;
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
 * Owns the `delete-vm` step: it issues the destroy exactly once and then waits
 * for its task. A VM that is already gone counts as deleted, and so does another
 * guest at the server's VMID, which is left alone.
 *
 * With the server goes what its migrations left on other nodes, or nothing would
 * know of it anymore. See {@see MigrationLeftoverService}.
 */
class DeleteVmJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, HandlesProxmoxErrors, InteractsWithQueue, Queueable, SerializesModels;

    public function retryUntil(): Carbon
    {
        return now()->addMinutes(30);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithDeletion, new GiveUpOnFailure(minutes: 10)];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
    ) {}

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        ServerBuildService $service,
        ProxmoxTaskWatcher $tasks,
        GuestIdentityService $identity,
        MigrationLeftoverService $leftovers,
    ): void {
        if (! $this->isDeleted($service, $tasks, $identity)) {
            return;
        }

        $deployment = $this->step->deployment;

        if ($deployment->type === DeploymentType::DELETE && ! $leftovers->removeGuests($deployment->server, $this->step)) {
            $this->release(3);

            return;
        }

        $this->step->markCompleted();
    }

    /**
     * Whether the VM on the server's own node is gone. If not, the job is released or has failed.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function isDeleted(ServerBuildService $service, ProxmoxTaskWatcher $tasks, GuestIdentityService $identity): bool
    {
        $server = $this->step->deployment->server;

        try {
            $this->step->kickOnce(function () use ($service, $identity, $server) {
                $identity->assertOwn($server);

                return $service->delete($server);
            });
        } catch (GuestIdentityException $e) {
            if ($e->owner === VmidOwner::UNKNOWN) {
                throw $e;
            }

            return true;
        } catch (RequestException $e) {
            if (! $this->isNonexistentVMError($e)) {
                throw $e;
            }

            $this->logSwallowedNonexistentVM($server, 'delete');

            // Already gone is already deleted.
            return true;
        }

        $upid = $this->step->task_upid;
        $task = filled($upid) ? $tasks->finished($server->node, $upid) : null;
        $reason = $task === null ? null : $tasks->failureReason($task);

        // The guest is still there and nothing is deleting it any more, so waiting only hides why.
        if ($reason !== null) {
            $this->fail(new RuntimeException("Proxmox couldn't delete the VM: {$reason}"));

            return false;
        }

        // The node lists a guest for a few seconds after its task is over.
        if ($task !== null || $service->isVmDeleted($server)) {
            return true;
        }

        $this->release(3);

        return false;
    }
}
