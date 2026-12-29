<?php

namespace App\Services\Servers;

use App\Enums\Server\VmidScopeType;
use App\Exceptions\Proxmox\NextVMIDRetrievalException;
use App\Exceptions\Service\Server\Allocation\NoUniqueVmidException;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerMigrationTransfer;
use App\Models\VmidScope;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Node\ProxmoxAllocationClient;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Hands out VMIDs, one scope at a time.
 *
 * Proxmox's `cluster/nextid` answers with the lowest free VMID "at time of
 * check" and reserves nothing, while the guest that takes it is only created
 * minutes later, after its image reaches the node. Two servers created at once
 * could both be given the same VMID, and anything else creating guests on the
 * cluster in those minutes (the Proxmox UI, another panel) could take it
 * first.
 *
 * So the panel picks the VMID itself, under a Postgres advisory lock per
 * scope, counting up from the last one it handed out: a deleted server's VMID
 * isn't given straight to the next one, only once the top of the range is
 * used up. The pick skips every VMID Proxmox has a guest for and every one the
 * panel has given a server or a migration under way. An operator can confine a
 * scope to a range, to keep clear of the VMIDs the Proxmox UI and other panels
 * use. Without one, the floor is Proxmox's `nextid`, which honors the
 * cluster's own `next-id` setting.
 */
class VmidAllocator
{
    /**
     * The first half of the advisory lock's key, per scope type, so cluster 3
     * and node 3 don't share a lock. Spells "VMIC" and "VMIN".
     */
    private const LOCK_NAMESPACES = [
        'cluster' => 0x564D4943,
        'node' => 0x564D494E,
    ];

    /** Proxmox's own bounds on a VMID. */
    public const MIN = 100;

    public const MAX = 999999999;

    public function __construct(
        private ProxmoxResourceClient $resources,
        private ProxmoxAllocationClient $allocation,
    ) {}

    /**
     * The scope a VMID on this node has to be unique in. The same test
     * {@see Server::isUniqueVmId()} uses.
     *
     * @return array{VmidScopeType, int}
     */
    public function scopeOf(Node $node): array
    {
        if ($node->cluster_id !== null && ! $node->cluster->isStandalone()) {
            return [VmidScopeType::CLUSTER, $node->cluster_id];
        }

        return [VmidScopeType::NODE, $node->id];
    }

    public function scopeRow(Node $node): VmidScope
    {
        [$type, $id] = $this->scopeOf($node);

        return VmidScope::query()->firstOrCreate(['scope_type' => $type, 'scope_id' => $id]);
    }

    /**
     * A VMID for a new guest on NODE.
     *
     * Inside a transaction, so the lock is held until the caller's own
     * transaction ends: a server created in the same transaction is in the
     * table before the next pick in its scope can run.
     *
     * @throws NoUniqueVmidException
     * @throws NextVMIDRetrievalException
     */
    public function allocate(Node $node): int
    {
        return $this->underLock($node, function (VmidScope $scope, array $taken) use ($node) {
            $floor = $scope->range_start ?? $this->proxmoxFloor($node);
            $ceiling = $scope->range_end ?? self::MAX;

            $start = $scope->next_vmid;
            if ($start === null || $start < $floor || $start > $ceiling) {
                $start = $floor;
            }

            // Up from the counter, then, once that end of the range is used
            // up, the VMIDs below it that have come free since.
            $vmid = $this->firstFree($taken, $start, $ceiling) ?? $this->firstFree($taken, $floor, $start - 1);

            if ($vmid === null) {
                throw new NoUniqueVmidException(
                    $scope->range_end !== null
                        ? __("Every VMID from :floor to :ceiling is taken. Widen the range on the node's settings.", ['floor' => $floor, 'ceiling' => $ceiling])
                        : __('There is no available VMID to use.'),
                );
            }

            $scope->forceFill(['next_vmid' => $vmid + 1])->save();

            return $vmid;
        });
    }

    /**
     * Reserves VMID, which the caller chose, for a new guest on NODE.
     *
     * The request checked it with Proxmox and the panel before the lock, so
     * another creation in the panel could have taken it in between: that is
     * checked again under the lock. A guest made outside the panel in the
     * meantime is Proxmox's to refuse when the guest is created.
     *
     * @throws NoUniqueVmidException
     */
    public function claim(Node $node, int $vmid): int
    {
        return DB::transaction(function () use ($node, $vmid) {
            $this->lock($node);

            if (in_array($vmid, $this->panelIds($node), true)) {
                throw new NoUniqueVmidException(__('VMID :vmid is taken.', ['vmid' => $vmid]));
            }

            return $vmid;
        });
    }

    /**
     * Sets the range NODE's scope hands VMIDs out from. A new range starts
     * over from its lowest free VMID: the counter belongs to the range it
     * counted in, and one left above a new range would make all of it
     * unusable.
     */
    public function setRange(Node $node, ?int $start, ?int $end): VmidScope
    {
        return DB::transaction(function () use ($node, $start, $end) {
            $this->lock($node);

            $scope = $this->scopeRow($node);
            $scope->fill(['range_start' => $start, 'range_end' => $end]);

            if ($scope->isDirty(['range_start', 'range_end'])) {
                $scope->next_vmid = null;
            }

            $scope->save();

            return $scope;
        });
    }

    /**
     * Gives SERVER a new VMID, for when the one it had was taken before its
     * guest was created. Safe only until then: nothing on Proxmox refers to
     * the VMID until the create call succeeds.
     *
     * @throws NoUniqueVmidException
     * @throws NextVMIDRetrievalException
     */
    public function reassign(Server $server): int
    {
        return DB::transaction(function () use ($server) {
            $vmid = $this->allocate($server->node);

            $server->forceFill(['vmid' => $vmid])->save();

            return $vmid;
        });
    }

    /**
     * Runs PICK with the scope's lock held, given the scope's row and every
     * VMID taken in it, as keys.
     *
     * @template T
     *
     * @param  callable(VmidScope, array<int, int>): T  $pick
     * @return T
     *
     * @throws NextVMIDRetrievalException
     */
    private function underLock(Node $node, callable $pick): mixed
    {
        return DB::transaction(function () use ($node, $pick) {
            $this->lock($node);

            $scope = $this->scopeRow($node);
            $taken = array_flip([...$this->guestIds($node), ...$this->panelIds($node)]);

            return $pick($scope, $taken);
        });
    }

    private function lock(Node $node): void
    {
        [$type, $id] = $this->scopeOf($node);

        DB::select('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACES[$type->value], $id]);
    }

    /**
     * @param  array<int, int>  $taken
     */
    private function firstFree(array $taken, int $from, int $to): ?int
    {
        for ($vmid = $from; $vmid <= $to; $vmid++) {
            if (! isset($taken[$vmid])) {
                return $vmid;
            }
        }

        return null;
    }

    /**
     * @throws NextVMIDRetrievalException
     */
    private function proxmoxFloor(Node $node): int
    {
        return max(self::MIN, $this->allocation->setNode($node)->getNextVMID());
    }

    /**
     * @return list<int>
     *
     * @throws NextVMIDRetrievalException
     */
    private function guestIds(Node $node): array
    {
        try {
            return $this->resources->setNode($node)->getGuestIds();
        } catch (Throwable $e) {
            throw new NextVMIDRetrievalException($e, $node);
        }
    }

    /**
     * VMIDs the panel has given servers in the scope, guest or not yet, and
     * the ones a server on its way there will have.
     *
     * @return list<int>
     */
    private function panelIds(Node $node): array
    {
        [$type] = $this->scopeOf($node);

        $nodes = $type === VmidScopeType::CLUSTER
            ? Node::query()->where('cluster_id', $node->cluster_id)->pluck('id')->all()
            : [$node->id];

        return Server::query()
            ->whereIn('node_id', $nodes)
            ->pluck('vmid')
            ->concat(ServerMigrationTransfer::query()->unfinished()->whereIn('destination_node_id', $nodes)->pluck('destination_vmid'))
            ->map(fn ($vmid): int => (int) $vmid)
            ->all();
    }
}
