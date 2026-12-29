<?php

namespace App\Jobs\Server;

use App\Enums\Server\ServerLifecycle;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\GuestCreationFailedException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithDeletion;
use App\Models\DeploymentStep;
use App\Models\ImageVersion;
use App\Models\Server;
use App\Services\Images\ImageResidencyService;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Servers\ServerBuildService;
use App\Services\Servers\VmidAllocator;
use App\Traits\Jobs\FailsWithStep;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function now;

/**
 * Owns the `import` step end to end: it starts the create exactly once and then
 * polls the same task to completion, releasing itself between checks. The
 * task's UPID is recorded on the step (via kickOnce), so a released or retried
 * run resumes polling instead of building a second guest.
 *
 * By the time this runs the disks are already on the node, so the work here is
 * a local copy into the server's storage rather than a transfer -- import
 * copies every time, and there are no linked clones on this path.
 */
class ImportVmJob implements ShouldQueue
{
    use Dispatchable, FailsWithStep, InteractsWithQueue, Queueable, SerializesModels;

    /** How many VMIDs one run tries before leaving the rest to the job's retries. */
    private const VMID_ATTEMPTS = 3;

    public int $backoff = 10;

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
     * Resolved out of the container rather than injected, so the job stays
     * serializable: only the step is queued.
     */
    private ImageResidencyService $residency;

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(ServerBuildService $service, ImageResidencyService $residency, VmidAllocator $vmids, ProxmoxTaskWatcher $tasks): void
    {
        if (! $this->isStillWanted()) {
            // Not a failure, and nothing for the steps after this one to do.
            $this->step->markCanceled();
            $this->chained = [];

            return;
        }

        $this->residency = $residency;

        $deployment = $this->step->deployment;
        $server = $deployment->server;
        $version = $deployment->imageVersion;

        $this->step->kickOnce(fn (): string => $this->create($service, $vmids, $server, $version));

        $upid = $this->step->task_upid;
        $task = filled($upid) ? $tasks->finished($server->node, $upid) : null;
        $reason = $task === null ? null : $tasks->failureReason($task);

        if ($reason !== null) {
            $this->fail(new GuestCreationFailedException($reason));

            return;
        }

        try {
            [$current, $total] = $service->getImportProgress($server->node, $upid);

            // Proxmox's reported total is authoritative and stable across polls,
            // so adopt it and clamp current to it — letting the total grow made
            // the percentage jump backwards. The step's seeded size, taken from
            // the image version rather than from a node, only gives the bar a
            // scale before the first poll lands.
            $this->step->update([
                'progress_current' => min($current, $total),
                'progress_total' => $total,
            ]);
        } catch (Exception|NotFoundExceptionInterface|ContainerExceptionInterface) {
            // The import task status is not always readable immediately; a
            // failed read just means we poll again rather than fail the step.
        }

        if (! $service->isVmCreated($server)) {
            $this->release(now()->addMilliseconds(250));

            return;
        }

        // While a guest is being created its config holds nothing but the lock, so a create this
        // job resumed could have been another guest's. The steps after this one rewrite the
        // guest, so it has to be the server's.
        if ($service->guestAtVmid($server) === VmidOwner::ANOTHER_GUEST) {
            $this->step->update(['task_upid' => null]);
            $this->release(now()->addSecond());

            return;
        }

        $this->step->markCompleted();
    }

    /**
     * Whether the server is still being installed. It can be deleted while its image downloads, and
     * a deletion that found no guest to delete would leave the one created here behind.
     *
     * Checked and recorded under the lock that a deletion takes: it either comes first and is seen
     * here, or finds that this step has started and looks for the guest.
     */
    private function isStillWanted(): bool
    {
        return DB::transaction(function () {
            $server = Server::query()->lockForUpdate()->find($this->step->deployment->server_id);

            if ($server?->lifecycle !== ServerLifecycle::INSTALLING) {
                return false;
            }

            $this->step->markRunning();

            return true;
        });
    }

    /**
     * Starts the create, or finds the one already running.
     *
     * A create Proxmox accepted can be one the panel never heard back about: the request timed
     * out, or the worker stopped before it recorded the task. Asking again then fails because
     * the VMID exists, and the guest that has it is this server's own.
     *
     * When another guest has the VMID, the server moves to a new one. It can be taken in the
     * minutes since it was handed out by the Proxmox UI or another panel, which don't know
     * about the panel's pick, and until the create succeeds nothing on Proxmox refers to it.
     *
     * @return string The create task's UPID, or empty when the running one can't be found.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function create(ServerBuildService $service, VmidAllocator $vmids, Server $server, ImageVersion $version): string
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $service->build($server, $version, $this->residency->volids($server->node, $version));
            } catch (RequestException $exception) {
                // Proxmox: "VM 105 already exists on node 'pve'" (or "CT 105 ...").
                if (! preg_match('/\\b(?:VM|CT) \\d+ already exists\\b/', $exception->getMessage())) {
                    throw $exception;
                }

                $owner = $service->guestAtVmid($server);

                if ($owner === VmidOwner::THIS_SERVER) {
                    Log::info('Resumed a server\'s create that was already running.', ['server' => $server->uuid]);

                    return $service->findCreateTask($server);
                }

                if ($attempt >= self::VMID_ATTEMPTS || $owner !== VmidOwner::ANOTHER_GUEST) {
                    throw $exception;
                }

                $taken = $server->vmid;
                $vmids->reassign($server);

                Log::warning('Moved a server to a new VMID: another guest has the one it was given.', [
                    'server' => $server->uuid,
                    'taken' => $taken,
                    'vmid' => $server->vmid,
                ]);
            }
        }
    }
}
