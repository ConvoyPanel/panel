<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Models\DeploymentStep;
use App\Models\ImageVersion;
use App\Models\Server;
use App\Services\Images\ImageResidencyService;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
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
use Illuminate\Support\Facades\Log;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Throwable;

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

    public function retryUntil(): Carbon
    {
        return now()->addMinutes(30);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new GiveUpOnFailure(minutes: 10)];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
    ) {}

    /**
     * Resolved out of the container rather than injected, so the job stays
     * serialisable: only the step is queued.
     */
    private ImageResidencyService $residency;

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(ServerBuildService $service, ImageResidencyService $residency, VmidAllocator $vmids): void
    {
        $this->residency = $residency;

        $deployment = $this->step->deployment;
        $server = $deployment->server;
        $version = $deployment->imageVersion;

        $this->step->kickOnce(fn () => $this->create($service, $vmids, $server, $version));

        try {
            [$current, $total] = $service->getImportProgress($server->node, $this->step->task_upid);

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

        if ($service->isVmCreated($server)) {
            $this->step->markCompleted();
        } else {
            $this->release(now()->addMilliseconds(250));
        }
    }

    /**
     * Starts the create, moving the server to a new VMID when its own was
     * taken in the minutes since it was handed out: by the Proxmox UI or
     * another panel, which don't know about the panel's pick. Until this call
     * succeeds nothing on Proxmox refers to the VMID, so it is safe to change.
     *
     * @return string The create task's UPID.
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
                if ($attempt >= self::VMID_ATTEMPTS || ! $this->isTakenByAnotherGuest($exception, $server)) {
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

    /**
     * Whether the create failed because some other guest has the VMID.
     *
     * Not when the guest there could be this server's own: a create Proxmox
     * accepted but whose task the panel never recorded, because the worker
     * stopped in between, leaves a guest that is still being created (locked
     * `create`) or that has this server's name. Moving the server then would
     * leave that guest behind with nothing to delete it. The job fails and is
     * retried instead, as it was before the panel moved servers at all.
     */
    private function isTakenByAnotherGuest(RequestException $exception, Server $server): bool
    {
        // Proxmox: "VM 105 already exists on node 'pve'" (or "CT 105 ...").
        if (! preg_match('/\\b(?:VM|CT) \\d+ already exists\\b/', $exception->getMessage())) {
            return false;
        }

        try {
            $guest = app(ProxmoxResourceClient::class)->setNode($server->node)->getGuest($server->vmid);
        } catch (Throwable) {
            return false;
        }

        return $guest !== null
            && ($guest['lock'] ?? null) !== 'create'
            && ($guest['name'] ?? null) !== $server->hostname;
    }
}
