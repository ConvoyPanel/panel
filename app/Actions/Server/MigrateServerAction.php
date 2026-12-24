<?php

namespace App\Actions\Server;

use App\Data\Server\Migration\MigrationDestination;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\MigrationDisposition;
use App\Enums\Server\MigrationTransport;
use App\Enums\Server\ProgressMode;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Proxmox\NextVMIDRetrievalException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Anchor\AnchorRequestException;
use App\Exceptions\Service\Server\Allocation\NoUniqueVmidException;
use App\Exceptions\Service\Server\MigrationRefusedException;
use App\Jobs\Server\CommitServerMigrationJob;
use App\Jobs\Server\DestroySourceGuestJob;
use App\Jobs\Server\DiscardMigrationArtifactJob;
use App\Jobs\Server\ExportGuestJob;
use App\Jobs\Server\FinishMigrationJob;
use App\Jobs\Server\InstallMigratedGuestJob;
use App\Jobs\Server\MigrateVmJob;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Jobs\Server\StartMigratedGuestJob;
use App\Jobs\Server\StopVmJob;
use App\Jobs\Server\VerifyMigratedGuestJob;
use App\Jobs\Server\WritePendingNetworkJob;
use App\Models\Address;
use App\Models\Deployment;
use App\Models\DeploymentStep;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\Storage;
use App\Services\Anchor\AnchorMigrationClient;
use App\Services\Nodes\NodeQuorumService;
use App\Services\Provisioners\ProvisioningService;
use App\Services\Proxmox\Node\ProxmoxAllocationClient;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Services\Servers\AnchorMigrationRollbackService;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\MigrationNetworkService;
use App\Services\Servers\MigrationOnbootService;
use App\Services\Servers\MigrationSpaceService;
use App\Services\Servers\PendingNetworkService;
use App\Services\Servers\ServerCreationService;
use App\Services\Servers\ServerMigrationService;
use App\Services\Servers\UnfinishedMigrationService;
use App\Services\Servers\VmidAllocator;
use App\Support\Jobs\DeploymentPulse;
use App\Traits\Actions\ManagesDeploymentLifecycle;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use RuntimeException;
use Throwable;

use function now;

/**
 * Builds and dispatches the chain that moves a server to another node.
 *
 * The order of writes is the whole design, and it is Neutron's: reserve the
 * destination binding, issue the task, commit only on success. Nothing about
 * the server's addresses changes before PVE confirms the guest landed, and the
 * addresses it is giving up stay assigned to it until then. A migration that
 * fails leaves a row describing where the guest still is.
 *
 * Preserve is one remote step. Reallocate is four, because a new address only
 * reaches a guest through cloud-init: stop it, move it offline (PVE migrates a
 * stopped guest to a node without the bridge quite happily, it just will not
 * start it there), rewrite the NIC and `ipconfig0` on the destination, then put
 * it back the way it was found. Going to a bridge of another name takes the
 * same four, with only the NIC to rewrite.
 *
 * A destination outside the source's cluster takes the Anchor transport
 * instead, and so does a member when the operator picks it, which is a longer
 * chain around the same rule. Its ordering is fixed
 * by docs/migration-anchor-contract.md and the invariant is one sentence: the
 * source guest is not destroyed until the destination guest is verified. Every
 * step before that is undone by restarting a guest nobody touched, which is
 * why {@see AnchorMigrationRollbackService} never has to restore anything, and
 * nothing after the source is asked to delete its copy is undone at all.
 */
class MigrateServerAction
{
    use ManagesDeploymentLifecycle;

    /** How many VMIDs to try for one the destination storage has no disks of. */
    private const MAX_VMID_ATTEMPTS = 25;

    public function __construct(
        private ServerMigrationService $migration,
        private ConnectionInterface $connection,
        private ProxmoxAllocationClient $allocation,
        private ServerCreationService $creation,
        private ProvisioningService $provisioning,
        private ProxmoxStorageClient $storages,
        private VmidAllocator $vmids,
        private AnchorMigrationClient $anchorClient,
        private GuestIdentityService $identity,
        private NodeQuorumService $quorum,
        private MigrationSpaceService $space,
        private MigrationNetworkService $networks,
    ) {}

    /**
     * @param  ?MigrationTransport  $transport  the operator's pick; null takes the default for that node
     * @param  ?int  $storageId  the same for the storage its disks go to
     * @param  ?int  $interfaceId  and for its network
     *
     * @throws MigrationRefusedException
     */
    public function execute(
        Server $server,
        Node $target,
        bool $acknowledged,
        ?MigrationTransport $transport = null,
        ?int $storageId = null,
        ?int $interfaceId = null,
    ): Deployment {
        $destination = $this->migration->resolve($server, $target, $transport, $storageId, $interfaceId);
        $candidate = $destination->candidate;
        $interface = $destination->interface;
        $wasRunning = $destination->preconditions->isRunning;

        if ($candidate->disposition === MigrationDisposition::Blocked) {
            throw new MigrationRefusedException(
                $candidate->blockedReason ?? __('This server can no longer be migrated to that node.'),
            );
        }

        if ($candidate->disposition === MigrationDisposition::Reallocate && ! $acknowledged) {
            throw new MigrationRefusedException(
                __('This server would get new IP addresses on that node. Confirm the address change before migrating.'),
            );
        }

        if ($interface === null && $server->addresses()->exists()) {
            throw new MigrationRefusedException(
                __(":target no longer has a network interface that can carry this server's addresses.", ['target' => $target->display_name]),
            );
        }

        $anchor = $candidate->transport === MigrationTransport::Anchor;

        // Refused again here, not only in the plan: the dialog's verdict can
        // be minutes old, and an Anchor that went away in between is a
        // migration that stops the guest and then cannot move it.
        if ($anchor) {
            $refusal = $this->migration->anchorRefusal($server, $target);

            if ($refusal !== null) {
                throw new MigrationRefusedException($refusal);
            }

            try {
                $this->anchorClient->downloadCa($server->node, $target);
            } catch (AnchorRequestException $exception) {
                throw new MigrationRefusedException(__(":target couldn't copy the server from :source: :reason", [
                    'target' => $target->display_name,
                    'source' => $server->node->display_name,
                    'reason' => $exception->getMessage(),
                ]));
            }

            $noRoom = $this->space->check($server, $target)->refusal;

            if ($noRoom !== null) {
                throw new MigrationRefusedException($noRoom);
            }

            // The copy replaces this VM, which is deleted at the end.
            $this->identity->assertOwn($server);
        } else {
            $this->identity->assertNotReplaced($server);
        }

        $this->quorum->assertPresent($server->node);
        $this->quorum->assertPresent($target);

        // A guest still waiting on its provisioner scripts names a snippet in
        // `cicustom` that exists only on this node. Carried to another one, it
        // would leave a guest that cannot start, so the scripts are given up
        // on first. Synchronously, because the move copies the config as it
        // stands.
        try {
            $this->provisioning->releaseNow($server);
        } catch (Throwable $e) {
            throw new MigrationRefusedException(
                __('This server is still waiting on its provisioner scripts, and their snippet could not be removed: :message', ['message' => $e->getMessage()]),
            );
        }

        // Allocated before the transaction: it is a Proxmox round trip, and
        // holding a write transaction open across the network is how a slow
        // node becomes a lock nobody can explain.
        $placement = $anchor ? $this->destinationPlacement($server, $target, $destination->storage) : null;

        /**
         * The chain is dispatched *after* the transaction, not inside it.
         *
         * A queue driver that runs a job inline -- `sync`, and the test suite
         * -- would otherwise run the whole migration inside this transaction,
         * and a failure anywhere in it would roll back the very rows the
         * failure is supposed to leave behind: the deployment, the failed
         * lifecycle, the record of what happened. The transaction's job is to
         * make the reservation and the deployment atomic with each other, and
         * that job is finished before anything is issued.
         */
        [$deployment, $dispatch] = $this->connection->transaction(function () use (
            $server,
            $target,
            $destination,
            $candidate,
            $interface,
            $wasRunning,
            $anchor,
            $placement,
        ) {
            // Asking both nodes took a while, and somebody may have started a
            // restore or a rebuild since.
            $this->migration->assertMovable(Server::query()->lockForUpdate()->findOrFail($server->id));

            if ($placement !== null) {
                $this->claimVmid($target, $placement[0]);
            }

            $deployment = $server->deployments()->create([
                'type' => DeploymentType::MIGRATE,
                'status' => DeploymentStatus::PENDING,
                'should_start_on_completion' => false,
                'requested_at' => now(),
                // The transfer has the same for the Anchor transport.
                'context' => $anchor ? null : ['move' => [
                    'node_id' => $target->id,
                    'interface_id' => $interface?->id,
                    'disposition' => $candidate->disposition->value,
                    'storage_map' => $this->storageIds($server, $destination),
                    'addresses' => $candidate->disposition === MigrationDisposition::Reallocate
                        ? $server->addresses()->pluck('id')->all()
                        : [],
                    'changes_network' => PendingNetworkService::isChangedBy($server, $interface, $candidate->disposition),
                ]],
            ]);

            [$reserved, $released] = $candidate->disposition === MigrationDisposition::Reallocate
                ? $this->reserveDestination($server, $interface, $deployment)
                : [[], []];

            $server->update(['lifecycle' => ServerLifecycle::MIGRATING]);

            if (! $anchor) {
                return [$deployment, fn () => Bus::chain(Arr::flatten([
                    $this->onStartUnlessOver($deployment),
                    $this->jobsFor($deployment, $target, $destination, $reserved, $released),
                    $this->onMoved($deployment),
                ]))
                    ->catch($this->onClusterFail($deployment, $reserved))
                    ->dispatch()];
            }

            /** @var array{int, Storage} $placement */
            [$vmid, $storage] = $placement;

            $transfer = ServerMigrationTransfer::create([
                'deployment_id' => $deployment->id,
                'server_id' => $server->id,
                'source_node_id' => $server->node_id,
                'destination_node_id' => $target->id,
                'source_vmid' => $server->vmid,
                'destination_vmid' => $vmid,
                'destination_storage' => $storage->name,
                'disposition' => $candidate->disposition,
                'destination_interface_id' => $interface?->id,
                'was_running' => $wasRunning,
            ]);

            return [$deployment, fn () => Bus::chain(Arr::flatten([
                $this->onStartUnlessOver($deployment),
                $this->anchorJobsFor($deployment, $transfer, $candidate->disposition, $interface, $reserved, $released, $storage, $wasRunning),
                $this->onMoved($deployment),
            ]))
                ->catch($this->onAnchorFail($deployment, $transfer, $reserved))
                ->dispatch()];
        });

        $dispatch();

        return $deployment;
    }

    /**
     * Where the guest lands on the destination: a free VMID, and the storage
     * its disks are restored onto.
     *
     * The VMID is the destination's to choose, because the two nodes number
     * their guests independently and both running a guest 100 is the normal
     * case rather than an edge one. Keeping the current VMID when it happens
     * to be free is worth the one extra call: an operator who has the number
     * written down somewhere keeps it, and a renumbering nobody asked for is a
     * small betrayal of that.
     *
     * Inside one cluster the VMID can never be kept. VMIDs are cluster-wide,
     * and the source still holds the guest's own until the copy is verified,
     * so the copy gets the next free VMID in the cluster's scope.
     *
     * Two nodes can also share a storage, where a disk is named for its
     * guest's VMID whichever node that guest is on. A VMID with disks there is
     * skipped: the restore would stop on the first name it finds taken.
     *
     * @return array{int, Storage}
     *
     * @throws MigrationRefusedException
     */
    private function destinationPlacement(Server $server, Node $target, Storage $storage): array
    {
        try {
            $keepsVmid = ! $this->migration->sharesCluster($server->node, $target)
                && Server::isUniqueVmId($target, $server->vmid)
                && $this->allocation->setNode($target)->isVMIDAvailable($server->vmid)
                && ! $this->storages->setNode($target)->hasDisksOf($storage->name, $server->vmid);

            if ($keepsVmid) {
                return [$server->vmid, $storage];
            }

            for ($attempt = 0; $attempt < self::MAX_VMID_ATTEMPTS; $attempt++) {
                $vmid = $this->creation->generateUniqueVmId($target);

                if (! $this->storages->setNode($target)->hasDisksOf($storage->name, $vmid)) {
                    return [$vmid, $storage];
                }
            }
        } catch (NoUniqueVmidException $exception) {
            throw new MigrationRefusedException($exception->getMessage());
        } catch (NextVMIDRetrievalException $exception) {
            throw new MigrationRefusedException(__(":target didn't answer when asked for a free VMID: :reason", [
                'target' => $target->display_name,
                'reason' => $exception->getPrevious()?->getMessage() ?? $exception->getMessage(),
            ]));
        } catch (RequestException|ConnectionException $exception) {
            throw new MigrationRefusedException(__("Couldn't read what is on \":storage\" on :target: :reason", [
                'storage' => $storage->name,
                'target' => $target->display_name,
                'reason' => $exception->getMessage(),
            ]));
        }

        throw new MigrationRefusedException(__(
            '":storage" on :target already has disks for every VMID Convoy tried. Set a VMID range that no other node on that storage uses in the node\'s settings.',
            ['storage' => $storage->name, 'target' => $target->display_name],
        ));
    }

    /**
     * Takes the destination VMID out of the numbers handed to new servers, for
     * as long as the transaction this runs in and then through the transfer's
     * own row. The allocator's counter alone doesn't cover a VMID the guest
     * keeps, and a server created meanwhile was given the same one.
     *
     * @throws MigrationRefusedException
     */
    private function claimVmid(Node $target, int $vmid): void
    {
        try {
            $this->vmids->claim($target, $vmid);
        } catch (NoUniqueVmidException) {
            throw new MigrationRefusedException(__('Another server was just given VMID :vmid on :target. Try again.', ['vmid' => $vmid, 'target' => $target->display_name]));
        }
    }

    /**
     * Take the destination addresses out of the pool before anything is issued,
     * and note which ones the server gives up. Reserved rather than assigned:
     * the server holds its current addresses until the guest has landed, and a
     * row that is `assigned` to two sets of addresses at once would be read as
     * one by every consumer of `$server->addresses`.
     *
     * @return array{array<int, int>, array<int, int>} reserved ids, released ids
     */
    private function reserveDestination(Server $server, NetworkInterface $interface, Deployment $deployment): array
    {
        $released = $server->addresses()->pluck('id')->all();

        $reserved = $this->networks->allocate($server, $interface);

        Address::query()
            ->whereIn('id', $reserved->pluck('id'))
            ->update([
                'state' => AddressState::Reserved,
                'state_reason' => AddressStateReason::Migration,
                'migration_deployment_id' => $deployment->id,
            ]);

        return [$reserved->pluck('id')->all(), $released];
    }

    /**
     * @param  array<int, int>  $reserved
     * @param  array<int, int>  $released
     * @return array<int, object>
     */
    private function jobsFor(
        Deployment $deployment,
        Node $target,
        MigrationDestination $destination,
        array $reserved,
        array $released,
    ): array {
        // A new address or bridge is written to the config on the other side,
        // so the guest is stopped for either.
        $online = $destination->candidate->canMigrateOnline;
        $restarts = $destination->preconditions->isRunning && ! $online;

        $rows = [];

        if ($restarts) {
            $rows[] = ['name' => 'stop-vm', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE];
        }

        $rows[] = ['name' => 'migrate-vm', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE];
        $rows[] = ['name' => 'rebind-network', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE];

        if ($restarts) {
            $rows[] = ['name' => 'start-vm', 'status' => DeploymentStatus::PENDING, 'progress_mode' => ProgressMode::INDETERMINATE];
        }

        $steps = $deployment->addSteps($rows)->values();
        $jobs = [];
        $cursor = 0;

        // Shut down rather than killed: the guest's disks are what moves.
        if ($restarts) {
            $jobs[] = new StopVmJob($steps[$cursor++], graceful: true);
        }

        $jobs[] = new MigrateVmJob($steps[$cursor++], $target->id, $online, $destination->storageMap);
        $jobs[] = new CommitServerMigrationJob(
            $steps[$cursor++],
            $target->id,
            $destination->interface?->id,
            $destination->candidate->disposition,
            $reserved,
            $released,
            storageMap: $this->storageIds($deployment->server, $destination),
            changesBridge: PendingNetworkService::changesBridge($deployment->server, $destination->interface),
        );

        if ($restarts) {
            $jobs[] = new StartMigratedGuestJob($steps[$cursor]);
        }

        return $jobs;
    }

    /**
     * The storages whose disks go to another one, by id. Inside a cluster a
     * storage name is one row, so the source's own names lead to them.
     *
     * @return array<int, int>
     */
    private function storageIds(Server $server, MigrationDestination $destination): array
    {
        return $server->node->storages()
            ->whereIn('storages.name', array_keys($destination->storageMap))
            ->pluck('storages.id')
            ->mapWithKeys(fn (int $id) => [$id => $destination->storage->id])
            ->all();
    }

    /**
     * The Anchor chain, in the order docs/migration-anchor-contract.md fixes.
     *
     * Read it as two halves either side of the source delete. Before it,
     * nothing has happened to the source guest but a stop, so any failure is
     * undone by starting it again. Once the delete is asked for, the
     * destination is verified and may hold the only copy, so the chain only
     * goes forward, even when the source never confirms the delete. There is
     * no step that is reversible only sometimes, which is the property that
     * makes the rollback a single service rather than a per-step unwind.
     *
     * `discard-artifact` sits on the reversible side although the contract
     * lists it last; {@see DiscardMigrationArtifactJob} explains why.
     *
     * @param  array<int, int>  $reserved
     * @param  array<int, int>  $released
     * @return array<int, object>
     */
    private function anchorJobsFor(
        Deployment $deployment,
        ServerMigrationTransfer $transfer,
        MigrationDisposition $disposition,
        ?NetworkInterface $interface,
        array $reserved,
        array $released,
        Storage $storage,
        bool $wasRunning,
    ): array {
        $indeterminate = fn (string $name) => [
            'name' => $name,
            'status' => DeploymentStatus::PENDING,
            'progress_mode' => ProgressMode::INDETERMINATE,
        ];

        // The two that move bytes report how many; the rest are remote calls
        // with nothing meaningful to count.
        $determinate = fn (string $name) => [
            'name' => $name,
            'status' => DeploymentStatus::PENDING,
            'progress_mode' => ProgressMode::DETERMINATE,
        ];

        $rows = [];

        // Unconditional, unlike the cluster path: the archive has to be taken
        // from a guest that is not writing to its disks.
        if ($wasRunning) {
            $rows[] = $indeterminate('stop-vm');
        }

        $rows[] = $determinate('export-guest');
        $rows[] = $determinate('install-guest');
        $rows[] = $indeterminate('verify-guest');
        $rows[] = $indeterminate('discard-artifact');
        $rows[] = $indeterminate('destroy-source');
        $rows[] = $indeterminate('rebind-network');

        if ($wasRunning) {
            $rows[] = $indeterminate('start-vm');
        }

        $steps = $deployment->addSteps($rows)->values();
        $jobs = [];
        $cursor = 0;

        // Shut down rather than killed, so the archive has everything the
        // guest wrote.
        if ($wasRunning) {
            $jobs[] = new StopVmJob($steps[$cursor++], graceful: true);
        }

        $jobs[] = new ExportGuestJob($steps[$cursor++], $transfer->id);
        $jobs[] = new InstallMigratedGuestJob($steps[$cursor++], $transfer->id);
        $jobs[] = new VerifyMigratedGuestJob($steps[$cursor++], $transfer->id);
        $jobs[] = new DiscardMigrationArtifactJob($steps[$cursor++], $transfer->id);
        $jobs[] = new DestroySourceGuestJob($steps[$cursor++], $transfer->id);

        return [...$jobs, ...self::anchorForwardJobs(
            $transfer,
            $steps[$cursor],
            $steps[$cursor + 1] ?? null,
            $interface?->id,
            $disposition,
            $reserved,
            $released,
            $storage->id,
        )];
    }

    /**
     * What follows `destroy-source`: move the row onto the destination copy,
     * then start it if the source was running. Built in one place because
     * {@see self::finish()} runs these again.
     *
     * The catch of a chain that an older version of the panel queued calls
     * this by its name, with these arguments.
     *
     * @param  array<int, int>  $reserved
     * @param  array<int, int>  $released
     * @return array<int, object>
     */
    private static function anchorForwardJobs(
        ServerMigrationTransfer $transfer,
        DeploymentStep $rebind,
        ?DeploymentStep $start,
        ?int $interfaceId,
        MigrationDisposition $disposition,
        array $reserved,
        array $released,
        ?int $storageId,
    ): array {
        $jobs = [new CommitServerMigrationJob(
            $rebind,
            $transfer->destination_node_id,
            $interfaceId,
            $disposition,
            $reserved,
            $released,
            $transfer->destination_vmid,
            $storageId,
            changesBridge: PendingNetworkService::changesBridge($transfer->server, NetworkInterface::find($interfaceId)),
        )];

        if ($start !== null) {
            $jobs[] = new StartMigratedGuestJob($start);
        }

        return $jobs;
    }

    /** The migration may have been undone before its first job got to run. */
    private function onStartUnlessOver(Deployment $deployment): callable
    {
        return fn () => Deployment::query()
            ->whereKey($deployment->id)
            ->where('status', DeploymentStatus::PENDING)
            ->update(['status' => DeploymentStatus::RUNNING, 'started_at' => now()]);
    }

    /** Reads the power state too: the last one is from before the move, when the server was shut down for it. */
    private function onMoved(Deployment $deployment): callable
    {
        return function () use ($deployment) {
            $deployment->complete();

            rescue(fn () => app(ProxmoxServerClient::class)->setServer($deployment->server()->firstOrFail())->getState(), report: false);
        };
    }

    /** A move that was canceled leaves nothing to look into, so the server doesn't count as failed. */
    private function onFailOrCancel(Deployment $deployment): callable
    {
        $fail = $this->onFail($deployment, ServerLifecycle::MIGRATION_FAILED);
        $cancel = $this->onFail($deployment, ServerLifecycle::READY);

        return fn (?Throwable $exception = null) => $deployment->refresh()->isCancelRequested()
            ? $cancel($exception)
            : $fail($exception);
    }

    /**
     * What a failed `qm migrate` leaves behind: the reserved addresses go back
     * to their pool, and a guest the panel stopped for the move is started
     * again if it never left the source. One that did leave is finished on its
     * new node, like in {@see self::onAnchorFail()}.
     *
     * @param  array<int, int>  $reserved
     */
    private function onClusterFail(Deployment $deployment, array $reserved): callable
    {
        $fail = $this->onFailOrCancel($deployment);

        return function (Throwable $exception) use ($fail, $deployment, $reserved) {
            if (UnfinishedMigrationService::isPastPointOfNoReturn($deployment->refresh())) {
                FinishMigrationJob::dispatchFor($deployment);

                return;
            }

            Address::releaseMigrationReservation($reserved);

            $fail($exception);

            if ($deployment->steps()->where('name', 'stop-vm')->exists() || app(MigrationOnbootService::class)->isHeld($deployment)) {
                RestartSourceGuestJob::dispatch($deployment->id, $deployment->server->node_id);
            }
        };
    }

    /**
     * What a failed Anchor migration does on its way out.
     *
     * Before the point of no return the rollback runs first and the
     * deployment is marked failed second, so the server is already back up by
     * the time the UI says the migration stopped.
     *
     * Past it -- the source has been asked to delete its copy -- nothing is
     * undone, because the verified copy on the destination may be the only
     * one left. What is left of the chain runs once more instead, whichever
     * job it stopped at.
     *
     * @param  array<int, int>  $reserved
     */
    private function onAnchorFail(Deployment $deployment, ServerMigrationTransfer $transfer, array $reserved): callable
    {
        $fail = $this->onFailOrCancel($deployment);

        return function (Throwable $exception) use ($fail, $deployment, $transfer, $reserved) {
            if (! $transfer->refresh()->isPastPointOfNoReturn()) {
                app(AnchorMigrationRollbackService::class)->rollback($transfer, $reserved);

                $fail($exception);

                return;
            }

            FinishMigrationJob::dispatchFor($deployment);
        };
    }

    /**
     * Runs what is left of a migration past the point of no return: moves the
     * row to where the guest is, if it isn't there yet, writes its network and
     * starts it. What the chain was given is read back, because the chain may
     * be lost.
     *
     * The server is flagged when nobody saw the source copy go.
     *
     * @throws MigrationRefusedException
     */
    public function finish(Deployment $deployment): void
    {
        if ($deployment->status->isTerminal()) {
            return;
        }

        $transfer = ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);
        $steps = $deployment->steps()->get()->keyBy('name');

        if ($transfer !== null) {
            $this->settleSource($transfer, $steps->get('destroy-source'));
        }

        // The version before kept no record of where it goes. Then only a server that is there
        // already gets here, whose network may have been written meanwhile.
        $isRecorded = $transfer !== null ? $transfer->disposition !== null : isset($deployment->context['move']);

        $jobs = array_filter(
            match (true) {
                ! $isRecorded || UnfinishedMigrationService::isNetworkPending($deployment) => $this->networkRest($steps),
                $transfer !== null => $this->anchorRest($transfer, $steps),
                default => $this->clusterRest($deployment, $steps),
            },
            fn (CommitServerMigrationJob|WritePendingNetworkJob|StartMigratedGuestJob $job) => $job->step->status !== DeploymentStatus::COMPLETED,
        );

        foreach ($jobs as $job) {
            // Or it would read how the last start ended instead of sending another.
            $job->step->update(['task_upid' => null]);
            $job->step->reopen();
        }

        // The first job may have to wait for a worker, and this isn't lost until then.
        DeploymentPulse::beat($deployment->id);

        Bus::chain([...$jobs, $this->onMoved($deployment)])
            ->catch($this->onFail($deployment, ServerLifecycle::MIGRATION_FAILED))
            ->dispatch();
    }

    private function settleSource(ServerMigrationTransfer $transfer, ?DeploymentStep $destroy): void
    {
        if ($transfer->isCommitted()) {
            $destroy?->markCompleted();

            return;
        }

        // One that already ended without an answer says more about why.
        if ($destroy?->status->isTerminal() === false) {
            $destroy->markFailed(new RuntimeException($transfer->unconfirmedDelete()));
        }

        if ($transfer->server->flag_reason !== ServerFlagReason::MIGRATION_SOURCE_UNCONFIRMED) {
            $transfer->flagSourceForReview();
        }
    }

    /**
     * What is left for a server that has moved and whose guest has the network of the node it left.
     * It stays on the node it is on now, because in a cluster Proxmox may have moved it again.
     *
     * @param  Collection<string, DeploymentStep>  $steps
     * @return array<int, object>
     */
    private function networkRest(Collection $steps): array
    {
        $jobs = [new WritePendingNetworkJob($steps->get('rebind-network'))];

        if ($steps->has('start-vm')) {
            $jobs[] = new StartMigratedGuestJob($steps->get('start-vm'));
        }

        return $jobs;
    }

    /**
     * @param  Collection<string, DeploymentStep>  $steps
     * @return array<int, object>
     */
    private function anchorRest(ServerMigrationTransfer $transfer, Collection $steps): array
    {
        $server = $transfer->server;

        [$reserved, $released] = $server->node_id === $transfer->destination_node_id
            ? [[], []]
            : $this->addressesToSwap($transfer->deployment, $transfer->disposition, $transfer->destinationInterface);

        return self::anchorForwardJobs(
            $transfer,
            $steps->get('rebind-network'),
            $steps->get('start-vm'),
            $transfer->destination_interface_id,
            $transfer->disposition,
            $reserved,
            $released,
            $transfer->destinationNode->storages()->where('storages.name', $transfer->destination_storage)->value('storages.id'),
        );
    }

    /**
     * @param  Collection<string, DeploymentStep>  $steps
     * @return array<int, object>
     */
    private function clusterRest(Deployment $deployment, Collection $steps): array
    {
        $move = $deployment->context['move'];
        $disposition = MigrationDisposition::from($move['disposition']);
        $interface = NetworkInterface::find($move['interface_id']);

        // Not by the node: once the guest is there, a poll moves the row as well.
        $isCommitted = $move['addresses'] === []
            || $deployment->server->addresses()->whereKey($move['addresses'])->doesntExist();

        [$reserved, $released] = $isCommitted
            ? [[], []]
            : $this->addressesToSwap($deployment, $disposition, $interface);

        $jobs = [new CommitServerMigrationJob(
            $steps->get('rebind-network'),
            $move['node_id'],
            $interface?->id,
            $disposition,
            $reserved,
            $released,
            storageMap: $move['storage_map'],
            changesBridge: $move['changes_network'],
        )];

        if ($steps->has('start-vm')) {
            $jobs[] = new StartMigratedGuestJob($steps->get('start-vm'));
        }

        return $jobs;
    }

    /**
     * What a server that isn't on its new network yet gets and gives up. The
     * reservation goes back to the pool when a migration ends as failed, so
     * trying it again can take another one.
     *
     * @return array{array<int, int>, array<int, int>} reserved ids, released ids
     *
     * @throws MigrationRefusedException
     */
    private function addressesToSwap(Deployment $deployment, ?MigrationDisposition $disposition, ?NetworkInterface $interface): array
    {
        if ($disposition !== MigrationDisposition::Reallocate || $interface === null) {
            return [[], []];
        }

        $reserved = Address::query()
            ->where('migration_deployment_id', $deployment->id)
            ->where('state_reason', AddressStateReason::Migration)
            ->pluck('id')
            ->all();

        return $reserved === []
            ? $this->connection->transaction(fn () => $this->reserveDestination($deployment->server, $interface, $deployment))
            : [$reserved, $deployment->server->addresses()->pluck('id')->all()];
    }
}
