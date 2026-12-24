<?php

namespace App\Services\Servers;

use App\Enums\Node\NodeStatus;
use App\Enums\Node\Storage\StorageContentType;
use App\Models\NetworkInterface;
use App\Models\Node;
use App\Models\Storage;
use App\Services\Addresses\AddressAvailabilityService;
use App\Services\Nodes\LiveStorageService;
use App\Services\Nodes\StorageCapacityService;
use Illuminate\Support\Collection;

/**
 * Picks the node, storage and bridge for a new server when the caller did not.
 *
 * An integration selling "a 2 GB server in Frankfurt" knows the region and the size, not
 * which host has room. Given tags it tries every node carrying all of them (every node, for an
 * empty list), emptiest first by memory, and takes the first that has a KVM storage with space
 * for the disk and a bridge with enough free addresses. Given a node it only fills in whichever
 * of the storage and bridge was left out.
 *
 * The result goes back through the create request's validation like any hand-picked placement,
 * so the capacity rules stay the last word. This only has to make a sensible first choice.
 */
class ServerPlacementResolver
{
    public function __construct(
        private LiveStorageService $liveStorage,
        private StorageCapacityService $capacity,
        private AddressAvailabilityService $addresses,
    ) {}

    /**
     * @param  list<string>|null  $tags  Null when the caller named a node.
     * @return array{node_id: int, storage_id: int, network_interface_id: int}|null
     */
    public function resolve(
        ?array $tags,
        ?int $nodeId,
        ?int $storageId,
        ?int $networkInterfaceId,
        int $cpu,
        int $memory,
        int $disk,
        int $ipv4Count,
        int $ipv6Count,
        ?int $vlanTag = null,
    ): ?array {
        $candidates = $nodeId !== null
            ? Node::query()->whereKey($nodeId)->get()
            : $this->nodesWithRoom($tags, $cpu, $memory);

        foreach ($candidates as $node) {
            $storage = $this->storageFor($node, $storageId, $disk);
            $interface = $this->interfaceFor($node, $networkInterfaceId, $ipv4Count, $ipv6Count, $vlanTag);

            if ($storage !== null && $interface !== null) {
                return [
                    'node_id' => $node->id,
                    'storage_id' => $storage,
                    'network_interface_id' => $interface,
                ];
            }
        }

        return null;
    }

    /**
     * Nodes carrying every tag that can take the server's CPU and memory, emptiest first.
     *
     * Memory is counted against what is already allocated, which is stricter than the
     * hand-picked path's per-request check: a scheduler that only asked "is this server smaller
     * than the node" would keep filling the first node forever.
     *
     * @return Collection<int, Node>
     */
    private function nodesWithRoom(?array $tags, int $cpu, int $memory): Collection
    {
        if ($tags === null) {
            return collect();
        }

        // A node switched off for new servers is being drained, and placement is how most
        // servers arrive.
        $query = Node::query()->where('is_accepting_servers', true);

        foreach ($tags as $tag) {
            $query->whereJsonContains('tags', $tag);
        }

        return $query
            ->withSum('servers as allocated_memory', 'memory')
            ->withSum('servers as allocated_cpu', 'cpu')
            ->get()
            ->reject(fn (Node $node) => $node->currentStatus() === NodeStatus::UNREACHABLE)
            ->map(function (Node $node) {
                $ceiling = $node->memoryCeiling();

                return [
                    'node' => $node,
                    'ceiling' => $ceiling,
                    'free' => $ceiling - (int) $node->getAttribute('allocated_memory'),
                ];
            })
            ->filter(fn (array $candidate) => $cpu <= $candidate['node']->cpu_count
                && $memory <= $candidate['free']
                && $this->hasCpuRoom($candidate['node'], $cpu))
            ->sortByDesc(fn (array $candidate) => $candidate['ceiling'] > 0 ? $candidate['free'] / $candidate['ceiling'] : 0)
            ->pluck('node')
            ->values();
    }

    /** Whether the node's vCPU overallocation, if it has one, leaves room for `$cpu` more. */
    private function hasCpuRoom(Node $node, int $cpu): bool
    {
        $ceiling = $node->cpuCeiling();

        return $ceiling === null || (int) $node->getAttribute('allocated_cpu') + $cpu <= $ceiling;
    }

    /**
     * A KVM storage on the node with room for the disk, the one with the most room first. One
     * that backups also go to, often a network share, only when there is no other.
     *
     * A storage the node did not report on (offline, or not yet polled) is kept as a last
     * resort rather than dropped, the same way the capacity rule fails open for it.
     */
    private function storageFor(Node $node, ?int $storageId, int $disk): ?int
    {
        if ($storageId !== null) {
            return $node->storages()->whereKey($storageId)->exists() ? $storageId : null;
        }

        // Only storages the operator leaves to the panel; one switched off can still be picked
        // by hand.
        $storages = $node->storages()->stores(StorageContentType::KVM)
            ->orderBy('storages.id')->get()
            ->filter(fn (Storage $storage) => $storage->settingsOn($node)['is_placement_target'])
            ->filter(fn (Storage $storage) => $this->capacity->rejects($node, $storage, $disk) === null)
            ->map(fn (Storage $storage) => [
                'id' => $storage->id,
                'holds_backups' => $storage->stores(StorageContentType::BACKUPS),
                'free' => $this->liveStorage->freeForConvoy($node, $storage),
            ])
            ->sortBy([['holds_backups', 'asc'], ['free', 'desc']]);

        return $storages->first()['id'] ?? null;
    }

    /**
     * The node's first bridge with enough free addresses for the server. Picking on its own, it
     * passes over bridges the operator kept out of placement; a bridge named by the caller is
     * taken either way.
     */
    private function interfaceFor(Node $node, ?int $networkInterfaceId, int $ipv4Count, int $ipv6Count, ?int $vlanTag): ?int
    {
        $interfaces = $node->networkInterfaces()
            ->where('is_missing', false)
            ->when(
                $networkInterfaceId !== null,
                fn ($query) => $query->whereKey($networkInterfaceId),
                fn ($query) => $query->where('is_placement_target', true),
            )
            ->orderBy('id')
            ->get();

        foreach ($interfaces as $interface) {
            /** @var NetworkInterface $interface */
            if (($ipv4Count === 0 && $ipv6Count === 0)
                || $this->addresses->hasSufficientAddresses($interface->id, $ipv4Count, $ipv6Count, $vlanTag)) {
                return $interface->id;
            }
        }

        return null;
    }
}
