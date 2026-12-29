<?php

namespace App\Jobs\Server;

use App\Data\Server\Migration\AddressChangeData;
use App\Enums\Audit\AuditEvent;
use App\Enums\Network\AddressState;
use App\Enums\Network\AddressStateReason;
use App\Enums\Server\MigrationDisposition;
use App\Exceptions\Proxmox\RequestException;
use App\Facades\Audit;
use App\Jobs\Middleware\GiveUpOnFailure;
use App\Jobs\Middleware\StopWithMigration;
use App\Models\Address;
use App\Models\DeploymentStep;
use App\Models\FirewallPolicy;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\SystemActor;
use App\Services\Servers\MigrationOnbootService;
use App\Services\Servers\PendingNetworkService;
use App\Services\Servers\PortForwardService;
use App\Services\Servers\ServerAddressChangeService;
use App\Services\Servers\ServerNetworkService;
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
use Illuminate\Support\Facades\DB;

/**
 * Owns the `rebind` step: the panel-side half of a migration, run only after
 * PVE reports the guest has actually landed.
 *
 * Nothing here is speculative. The reservation made before the task was issued
 * is turned into an assignment, the addresses the server is giving up go back
 * to their pool, and `node_id` / `network_interface_id` follow. Doing it in this
 * order is the Neutron rule: the destination binding is created and validated
 * before the guest is committed to the move, and the source binding is not
 * released until the destination is confirmed.
 *
 * On a reallocation the guest's own config is rewritten too, because the new
 * address means nothing to it until `ipconfig0` and the NIC's bridge say so.
 * That write happens here rather than before the move for the obvious reason:
 * before the move it would have been written to the wrong node. It can fail
 * after the server has moved, and the guest is kept off until it is made
 * ({@see PendingNetworkService}).
 */
class CommitServerMigrationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use FailsWithStep {
        failed as private failStep;
    }

    /**
     * Declared here so that a job queued by an older version of the panel has it.
     *
     * @var array<int, int> the storages of disks `qm migrate` put on another one, by id
     */
    public array $storageMap = [];

    /** The same. Whether the network is a bridge of another name, which the guest has to be connected to. */
    public bool $changesBridge = false;

    /** Past the window below, so that decides when to stop and keeps the reason. */
    public function retryUntil(): Carbon
    {
        return now()->addMinutes(FinishMigrationJob::PATIENCE_MINUTES + 5);
    }

    public function middleware(): array
    {
        return [new SkipIfBatchCancelled, new StopWithMigration, new GiveUpOnFailure(FinishMigrationJob::PATIENCE_MINUTES)];
    }

    public function __construct(
        #[WithoutRelations]
        public DeploymentStep $step,
        public int $targetNodeId,
        public ?int $targetInterfaceId,
        public MigrationDisposition $disposition,
        /** @var array<int, int> addresses reserved on the destination before the task was issued */
        public array $reservedAddressIds = [],
        /** @var array<int, int> addresses the server gives up, released only now */
        public array $releasedAddressIds = [],
        /**
         * The guest's VMID on the destination, when it changed.
         *
         * Null for `qm migrate`, which keeps the guest's VMID. The Anchor
         * transport restores a copy under a VMID picked for the destination:
         * between clusters because each numbers its own guests, inside one
         * because the source still holds the old VMID while the copy is made.
         * The row has to follow it or every URL the panel builds afterwards
         * points at somebody else's guest.
         */
        public ?int $destinationVmid = null,
        /** The destination's storage row, for the same reason. */
        public ?int $destinationStorageId = null,
        array $storageMap = [],
        bool $changesBridge = false,
    ) {
        $this->storageMap = $storageMap;
        $this->changesBridge = $changesBridge;
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function handle(
        ServerNetworkService $network,
        PortForwardService $forwards,
        PendingNetworkService $pending,
        MigrationOnbootService $onboot,
        ServerAddressChangeService $changes,
    ): void {
        $this->step->markRunning();

        $deployment = $this->step->deployment;
        $server = $deployment->server;
        $target = Node::findOrFail($this->targetNodeId);
        $previous = $server->node;
        $before = (clone $server)->loadMissing('networkInterface');

        DB::transaction(function () use ($deployment, $server, $target, $previous, $before, $network, $forwards, $onboot, $changes): void {
            $addresses = $this->replacedAddresses($server);

            if ($this->releasedAddressIds !== []) {
                Address::query()
                    ->whereIn('id', $this->releasedAddressIds)
                    ->where('server_id', $server->id)
                    ->update([
                        'server_id' => null,
                        'state' => AddressState::Available,
                        'state_reason' => null,
                    ]);
            }

            if ($this->reservedAddressIds !== []) {
                Address::query()
                    ->whereIn('id', $this->reservedAddressIds)
                    ->where('state_reason', AddressStateReason::Migration)
                    ->update([
                        'server_id' => $server->id,
                        'state' => AddressState::Assigned,
                        'state_reason' => null,
                        'migration_deployment_id' => null,
                    ]);
            }

            // A poll landing between the PVE task finishing and this job
            // running sees the guest on the destination and re-homes it
            // itself -- and, for a reallocation, flags it, because the
            // destination bridge legitimately does not carry the pool the
            // server still holds. This job knows where the guest is and what
            // its bindings should be, so a placement flag is stale by the
            // time it is written and would otherwise block the sync below. A
            // flag about a copy left on the source stays: this doesn't
            // resolve it.
            $clearsFlag = $server->placementInDoubt();
            $changesAddresses = $this->disposition === MigrationDisposition::Reallocate;
            $startsOnBoot = ($server->pending_network['starts_on_boot'] ?? false) || $onboot->isHeld($deployment);

            $server->forceFill([
                'node_id' => $target->id,
                'network_interface_id' => $this->targetInterfaceId,
                'vmid' => $this->destinationVmid ?? $server->vmid,
                'storage_id' => $this->destinationStorageId ?? $this->storageMap[$server->storage_id] ?? $server->storage_id,
                // A released address may have been this server's primary; the
                // FK is nullOnDelete, not nullOnRelease, so clear it here. A
                // replacement is picked once the new ones are assigned.
                'primary_ipv4_address_id' => $this->stillHeld($server->primary_ipv4_address_id),
                'primary_ipv6_address_id' => $this->stillHeld($server->primary_ipv6_address_id),
                ...($changesAddresses || $this->changesBridge || $startsOnBoot ? ['pending_network' => [
                    'deployment_id' => $deployment->id,
                    'changes_addresses' => $changesAddresses,
                    // Handed over by an earlier attempt, for `qm migrate`.
                    'starts_on_boot' => $startsOnBoot,
                ]] : []),
                ...($clearsFlag ? ['flagged_at' => null, 'flag_reason' => null, 'flag_properties' => null] : []),
            ])->save();

            if ($deployment->context['holds_onboot'] ?? false) {
                $onboot->setHeld($deployment, false);
            }

            // The operator's own request was audited when they made it; this
            // records that the guest actually landed, from a queue worker with
            // nobody logged in -- the same actor the placement reconciler uses.
            // The Anchor transport restores every disk onto one storage.
            // `qm migrate` keeps each one's storage name unless it was told
            // another, and inside a cluster that is the same row.
            if ($this->destinationStorageId !== null) {
                $server->disks()->update(['storage_id' => $this->destinationStorageId]);
            }

            $server->disks()->whereIn('storage_id', array_keys($this->storageMap))->get()
                ->each(fn (ServerDisk $disk) => $disk->update(['storage_id' => $this->storageMap[$disk->storage_id]]));

            // Once: a retry of the sync below runs this again.
            if ($previous->isNot($target)) {
                Audit::record(
                    AuditEvent::ADMIN_SERVER_REHOMED,
                    $server,
                    [
                        'from' => $previous->name,
                        'to' => $target->name,
                        'vmid' => $server->vmid,
                        'disposition' => $this->disposition->value,
                    ],
                    SystemActor::instance(),
                );
            }

            // Refresh so everything after this reads the destination node and
            // bridge rather than the ones this job started with.
            $server->refresh();

            if ($this->releasedAddressIds !== []) {
                $network->keepPrimaryAddressesHeld($server);
            }

            $changes->record($server, $addresses, $forwards->follow($server, $before));
        });

        // The guest arrives with the policy groups of the node it left, which
        // the new one may not have. Without any policy there is nothing to swap.
        if (FirewallPolicy::query()->exists()) {
            SyncServerFirewallPoliciesJob::dispatch($server->id);
        }

        $pending->write($server);

        $this->step->markCompleted();
    }

    /**
     * The addresses this gives up, each with the one that takes its place. None
     * on a retry, when they have been replaced already.
     *
     * @return list<AddressChangeData>
     */
    private function replacedAddresses(Server $server): array
    {
        $primaries = [$server->primary_ipv4_address_id, $server->primary_ipv6_address_id];

        return AddressChangeData::pair(
            Address::query()
                ->whereIn('id', $this->releasedAddressIds)
                ->where('server_id', $server->id)
                ->orderBy('ip')
                ->get()
                ->sortBy(fn (Address $address) => in_array($address->id, $primaries, true) ? 0 : 1),
            // The first becomes the primary one, as keepPrimaryAddressesHeld() has it.
            Address::query()
                ->whereIn('id', $this->reservedAddressIds)
                ->where('state_reason', AddressStateReason::Migration)
                ->orderBy('ip')
                ->get(),
        );
    }

    /** Null out a primary address the server no longer holds. */
    private function stillHeld(?int $addressId): ?int
    {
        if ($addressId === null || ! in_array($addressId, $this->releasedAddressIds, true)) {
            return $addressId;
        }

        return null;
    }

    /**
     * The reservation must not outlive the migration, or those addresses are
     * held out of the pool for nothing. The chain's catch has run by now, and
     * a migration it left running is being finished with them
     * ({@see FinishMigrationJob}).
     */
    public function failed(?\Throwable $exception): void
    {
        if ($this->step->deployment()->firstOrFail()->status->isTerminal()) {
            Address::releaseMigrationReservation($this->reservedAddressIds);
        }

        $this->failStep($exception);
    }
}
