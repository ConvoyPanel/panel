<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\PowerState;
use App\Enums\Server\UncheckedGuest;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Models\DeploymentStep;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Services\Anchor\AnchorMigrationClient;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Traits\HandlesProxmoxErrors;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * What the migrations of a server that is being deleted left on nodes it isn't on: exports, the
 * copy of one that was undone, the VM of one that couldn't switch the server over, and an old VM
 * that nobody saw go. All of them have the customer's disks.
 *
 * Undoing a migration removes its copy too ({@see AnchorMigrationRollbackService}), but tries for
 * a day at most, and nothing knows of the copy anymore once the server is gone.
 *
 * Every method can be repeated, and has to be until it says that nothing is left.
 */
class MigrationLeftoverService
{
    use HandlesProxmoxErrors;

    /** Anchor deletes an export after a day, and forgets the job that made it. */
    private const EXPORT_HOURS = 25;

    /** How long a VM that nothing says the owner of may still be one that Anchor is removing. */
    private const REMOVAL_MINUTES = 10;

    public function __construct(
        private AnchorMigrationClient $anchor,
        private ProxmoxMigrationClient $guests,
        private ProxmoxTaskWatcher $tasks,
        private GuestIdentityService $identity,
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

            $artifact = $transfer->artifact;

            // With a checksum it was finished and has been deleted since. Without one, nobody saw how it
            // ended.
            if ($artifact === null && $transfer->sha256 === null) {
                $job = $this->unlessGone(fn () => $this->anchor->exportStatus($transfer->sourceNode, $transfer->export_job_id));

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
     * @throws RequestException
     */
    public function removeGuests(Server $server, DeploymentStep $step): bool
    {
        foreach ($this->transfers($server) as $transfer) {
            if (! $this->removeCopy($server, $transfer, $step)) {
                return false;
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
        $node = $step->task_upid === null ? $this->clusterDestination($server) : null;

        return $node === null || $this->removeGuest($server, $node, $server->vmid, $step);
    }

    /**
     * The nodes that something may be left on, for saying which one doesn't answer.
     *
     * @return Collection<int, Node>
     */
    public function nodes(Server $server): Collection
    {
        return $this->transfers($server)
            ->toBase()
            ->flatMap(fn (ServerMigrationTransfer $transfer) => [$transfer->sourceNode, $transfer->destinationNode])
            ->push($this->clusterDestination($server))
            ->filter()
            ->unique('id')
            ->values();
    }

    /** What the restore on the destination made of the server's VM, or is still making. */
    private function removeCopy(Server $server, ServerMigrationTransfer $transfer, DeploymentStep $step): bool
    {
        // Nothing was restored, or it is the server's VM now or was until a later move.
        if ($transfer->install_job_id === null
            || $transfer->deployment->status === DeploymentStatus::COMPLETED
            || $this->isOwn($server, $transfer->destination_node_id, $transfer->destination_vmid)) {
            return true;
        }

        if (! $this->endInstall($transfer)
            || ! $this->removeGuest($server, $transfer->destinationNode, $transfer->destination_vmid, $step)) {
            return false;
        }

        return $transfer->update(['install_job_id' => null]);
    }

    /**
     * Whether the restore on the destination is over, so that nothing makes a VM there anymore.
     * Cancels one that isn't.
     *
     * @throws AnchorRequestException
     */
    public function endInstall(ServerMigrationTransfer $transfer): bool
    {
        $node = $transfer->destinationNode;
        $jobId = (string) $transfer->install_job_id;

        if ($this->unlessGone(fn () => $this->anchor->installStatus($node, $jobId))?->status->isTerminal() !== false) {
            return true;
        }

        $this->unlessGone(fn () => $this->anchor->cancelInstall($node, $jobId));

        return false;
    }

    /**
     * Whether the VM there is gone, or isn't the server's.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    private function removeGuest(Server $server, Node $node, int $vmid, DeploymentStep $step): bool
    {
        try {
            $owner = $this->identity->identify($server, $node, $vmid);

            if ($owner === VmidOwner::NO_GUEST || $owner === VmidOwner::ANOTHER_GUEST) {
                return true;
            }

            if ($owner === VmidOwner::UNKNOWN) {
                if (now()->subMinutes(self::REMOVAL_MINUTES)->lt($step->started_at)) {
                    return false;
                }

                throw new RuntimeException(sprintf(
                    "VMID %d on %s has a VM that Convoy can't tell apart from someone else's.", $vmid, $node->name,
                ));
            }

            $deletion = $step->deployment;
            $key = "{$node->id}-{$vmid}";
            $upid = $deletion->context['leftovers'][$key] ?? null;

            if ($upid === null) {
                $client = $this->guests->unchecked(UncheckedGuest::MIGRATION_COPY);

                if ($this->isRunning($node, $vmid)) {
                    $reason = $this->await($node, $client->stopGuest($node, $vmid));

                    if ($reason !== null) {
                        throw new RuntimeException("Proxmox couldn't stop VMID {$vmid} on {$node->name}, which a migration left there: {$reason}");
                    }

                    // Proxmox doesn't delete one that runs.
                    if ($this->isRunning($node, $vmid)) {
                        return false;
                    }
                }

                $upid = $client->destroyGuest($node, $vmid);
                // Large disks can take longer than this waits, and a second request would fail.
                $deletion->forceFill(['context' => array_replace_recursive($deletion->context ?? [], ['leftovers' => [$key => $upid]])])->save();
            }

            $reason = $this->await($node, $upid);

            if ($this->identity->identify($server, $node, $vmid) === VmidOwner::NO_GUEST) {
                return true;
            }

            if ($reason !== null) {
                throw new RuntimeException("Proxmox couldn't delete VMID {$vmid} on {$node->name}, which a migration left there: {$reason}");
            }

            return false;
        } catch (RequestException $e) {
            // Undoing the migration was at it at the same time.
            if ($this->isNonexistentVMError($e)) {
                return true;
            }

            throw $e;
        } catch (ConnectionException $e) {
            throw new ConnectionException("The VM that a migration left on {$node->name}, VMID {$vmid}, couldn't be deleted: {$e->getMessage()}", previous: $e);
        }
    }

    /**
     * @phpstan-impure
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    private function isRunning(Node $node, int $vmid): bool
    {
        return ($this->guests->getGuestStatus($node, $vmid)['status'] ?? null) === PowerState::RUNNING->value;
    }

    /** Why the task failed, or null when it didn't or still runs. */
    private function await(Node $node, ?string $upid): ?string
    {
        $task = $upid === null ? null : $this->tasks->await($node, $upid, seconds: 10);

        return $task === null ? null : $this->tasks->failureReason($task);
    }

    /** Where `qm migrate` was moving the server's VM when its last migration failed. */
    private function clusterDestination(Server $server): ?Node
    {
        $deployment = $server->deployments()->where('type', DeploymentType::MIGRATE)->latest('id')->first();
        $nodeId = $deployment?->context['move']['node_id'] ?? null;

        return $nodeId === null || $deployment->status === DeploymentStatus::COMPLETED || $nodeId === $server->node_id
            ? null
            : Node::find($nodeId);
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
