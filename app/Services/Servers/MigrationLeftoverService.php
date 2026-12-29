<?php

namespace App\Services\Servers;

use App\Data\Anchor\AnchorJobData;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Exceptions\Service\Server\LeftoverInUseException;
use App\Exceptions\Service\Server\UnrecognizedLeftoverException;
use App\Jobs\Server\RemoveLeftoverGuestJob;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Anchor\AnchorMigrationClient;
use App\Support\Jobs\TransientFailure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * What the migrations of a server that is being deleted left on nodes it isn't on: exports, the
 * copy of one that was undone, the VM of one that couldn't switch the server over, and an old VM
 * that nobody saw go. All of them have the customer's disks.
 *
 * Undoing a migration removes its copy too ({@see AnchorMigrationRollbackService}), but tries for
 * a day at most, and nothing knows of the copy anymore once the server is gone.
 *
 * The deletion doesn't wait for a node that is away and may have nothing: a job goes on without
 * it ({@see RemoveLeftoverGuestJob}). It does for the one that has the server's only VM, and it
 * fails for a VM that runs.
 *
 * Every method can be repeated, and has to be until it says that nothing is left.
 */
class MigrationLeftoverService
{
    /** Anchor deletes an export after a day or when it restarts, and forgets the job that made it. */
    private const EXPORT_HOURS = 25;

    /** How long a deletion waits for a VM that nothing says the owner of. Anchor may be removing it. */
    private const REMOVAL_MINUTES = 2;

    public function __construct(
        private AnchorMigrationClient $anchor,
        private LeftoverGuestService $guests,
    ) {}

    /**
     * Ends an export of the server's VM that still runs, which keeps the VM locked, and deletes
     * the archives.
     *
     * @throws AnchorRequestException
     */
    public function removeExports(Server $server): bool
    {
        foreach ($this->transfers($server) as $transfer) {
            if ($transfer->export_job_id === null || $transfer->updated_at?->lt(now()->subHours(self::EXPORT_HOURS))) {
                continue;
            }

            try {
                if (! $this->removeExport($transfer)) {
                    return false;
                }
            } catch (AnchorRequestException $e) {
                // Only an export on the server's own node keeps its VM locked. Anchor deletes the
                // others by itself.
                if ($this->isOwn($server, $transfer->source_node_id, $transfer->source_vmid)) {
                    throw $e;
                }
            }
        }

        return true;
    }

    /** @throws AnchorRequestException */
    private function removeExport(ServerMigrationTransfer $transfer): bool
    {
        $artifact = $transfer->artifact;

        // With a checksum it was finished and has been deleted since. Without one, nobody saw how it
        // ended.
        if ($artifact === null && $transfer->sha256 === null) {
            $job = $this->unlessGone(fn (): AnchorJobData => $this->anchor->exportStatus($transfer->sourceNode, $transfer->export_job_id));

            if ($job?->status->isTerminal() === false) {
                $this->unlessGone(fn () => $this->anchor->cancelExport($transfer->sourceNode, $transfer->export_job_id));

                return false;
            }

            $artifact = $job?->artifact;
        }

        if ($artifact !== null) {
            $this->unlessGone(fn () => $this->anchor->discard($transfer->sourceNode, $artifact));
            $transfer->update(['artifact' => null, 'export_job_id' => null]);
        }

        return true;
    }

    /**
     * Deletes the server's VMs on nodes that it isn't on.
     *
     * @param  DeploymentStep  $step  the deletion's, whose `task_upid` says that the VM on its own node was there
     *
     * @throws AnchorRequestException
     * @throws ConnectionException
     * @throws LeftoverInUseException
     * @throws RequestException
     */
    public function removeGuests(Server $server, DeploymentStep $step): bool
    {
        foreach ($this->transfers($server) as $transfer) {
            if ($this->hasCopy($server, $transfer)) {
                $isGone = $this->removeGuest(
                    $server, $transfer->destinationNode, $transfer->destination_vmid, $step,
                    isOnlyVm: $this->isSwitchPending($server, $transfer),
                    installJobId: $transfer->install_job_id,
                );

                if (! $isGone) {
                    return false;
                }

                $transfer->update(['install_job_id' => null]);
            }

            // Deleting it was asked for, and it never said that it was gone.
            if ($transfer->isPastPointOfNoReturn()
                && ! $transfer->isCommitted()
                && ! $this->isOwn($server, $transfer->source_node_id, $transfer->source_vmid)) {
                if (! $this->removeGuest($server, $transfer->sourceNode, $transfer->source_vmid, $step)) {
                    return false;
                }

                $transfer->update(['source_destroyed_at' => now()]);
            }
        }

        // In a cluster a VMID is one VM, so `qm migrate` left none if it was on the server's own node.
        $deployment = $step->task_upid === null ? $this->lastClusterMove($server) : null;

        return $deployment === null || $this->removeGuest(
            $server, Node::findOrFail($deployment->context['move']['node_id']), $server->vmid, $step,
            isOnlyVm: UnfinishedMigrationService::isPastPointOfNoReturn($deployment),
        );
    }

    /**
     * The nodes besides its own that a deletion of the server waits for, for saying which one
     * doesn't answer.
     *
     * @return Collection<int, Node>
     */
    public function neededNodes(Server $server): Collection
    {
        $move = $this->lastClusterMove($server);

        return $this->transfers($server)
            ->toBase()
            ->filter(fn (ServerMigrationTransfer $transfer): bool => $this->isSwitchPending($server, $transfer) && $this->hasCopy($server, $transfer))
            ->map(fn (ServerMigrationTransfer $transfer) => $transfer->destinationNode)
            ->when(
                $move !== null && UnfinishedMigrationService::isPastPointOfNoReturn($move),
                fn (Collection $nodes) => $nodes->push(Node::find($move->context['move']['node_id'])),
            )
            ->filter()
            ->values();
    }

    /** Whether a restore made a VM on the destination that isn't the server's now, and wasn't until a later move. */
    private function hasCopy(Server $server, ServerMigrationTransfer $transfer): bool
    {
        return $transfer->install_job_id !== null
            && $transfer->deployment->status !== DeploymentStatus::COMPLETED
            && ! $this->isOwn($server, $transfer->destination_node_id, $transfer->destination_vmid);
    }

    /** Whether Convoy still has the server where that migration has deleted its VM. */
    private function isSwitchPending(Server $server, ServerMigrationTransfer $transfer): bool
    {
        return $transfer->isPastPointOfNoReturn()
            && $this->isOwn($server, $transfer->source_node_id, $transfer->source_vmid);
    }

    /**
     * Whether the VM there is gone, isn't the server's, or is left to a job.
     *
     * @param  bool  $isOnlyVm  Whether it is the one the server has, so that the server can't go before it.
     *
     * @throws AnchorRequestException
     * @throws ConnectionException
     * @throws LeftoverInUseException
     * @throws RequestException
     */
    private function removeGuest(Server $server, Node $node, int $vmid, DeploymentStep $step, bool $isOnlyVm = false, ?string $installJobId = null): bool
    {
        try {
            return ($installJobId === null || $this->endInstall($node, $installJobId))
                && $this->guests->remove($server, $node, $vmid);
        } catch (AnchorRequestException|ConnectionException|RequestException|UnrecognizedLeftoverException $e) {
            if ($e instanceof UnrecognizedLeftoverException && now()->subMinutes(self::REMOVAL_MINUTES)->lt($step->started_at)) {
                return false;
            }

            // Proxmox answers 500 when it refuses to delete the VM, and why is for whoever deletes the
            // server.
            if ($isOnlyVm || ($e instanceof RequestException && $e->response->status() === 500 && ! TransientFailure::is($e))) {
                throw $e instanceof ConnectionException
                    ? new ConnectionException("The VM that a migration left on {$node->name}, VMID {$vmid}, couldn't be deleted: {$e->getMessage()}", previous: $e)
                    : $e;
            }

            Log::warning("Couldn't delete the VM that a migration left on another node together with its server. A job tries it again.", [
                'server' => $server->id,
                'node' => $node->name,
                'vmid' => $vmid,
                'error' => $e->getMessage(),
            ]);

            RemoveLeftoverGuestJob::dispatch($server->id, (string) $server->smbios_uuid, $node->id, $vmid, $installJobId);

            return true;
        }
    }

    /**
     * Whether a restore is over, so that nothing makes a VM there anymore. Cancels one that isn't.
     *
     * @throws AnchorRequestException
     */
    public function endInstall(Node $node, string $jobId): bool
    {
        if ($this->unlessGone(fn (): AnchorJobData => $this->anchor->installStatus($node, $jobId))?->status->isTerminal() !== false) {
            return true;
        }

        $this->unlessGone(fn () => $this->anchor->cancelInstall($node, $jobId));

        return false;
    }

    /** The server's last migration if that was a `qm migrate` that failed on the way to another node. */
    private function lastClusterMove(Server $server): ?Deployment
    {
        $deployment = $server->deployments()->where('type', DeploymentType::MIGRATE)->latest('id')->first();
        $nodeId = $deployment?->context['move']['node_id'] ?? null;

        return $nodeId === null
            || $deployment->status === DeploymentStatus::COMPLETED
            || $nodeId === $server->node_id
            || Node::whereKey($nodeId)->doesntExist()
                ? null
                : $deployment;
    }

    /** @return EloquentCollection<int, ServerMigrationTransfer> */
    private function transfers(Server $server): EloquentCollection
    {
        return ServerMigrationTransfer::query()
            ->whereBelongsTo($server)
            ->with(['deployment', 'sourceNode', 'destinationNode'])
            ->oldest('id')
            ->get();
    }

    private function isOwn(Server $server, int $nodeId, int $vmid): bool
    {
        return $server->node_id === $nodeId && $server->vmid === $vmid;
    }

    /**
     * What Anchor answers, or null when it doesn't know the job or the archive anymore.
     *
     * @template T
     *
     * @param  callable(): T  $call
     * @return ?T
     */
    private function unlessGone(callable $call): mixed
    {
        try {
            return $call();
        } catch (AnchorRequestException $e) {
            return $e->status === 404 ? null : throw $e;
        }
    }
}
