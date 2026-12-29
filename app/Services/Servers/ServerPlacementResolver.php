<?php

namespace App\Services\Servers;

use App\Data\Server\Placement\ServerNetworkData;
use App\Data\Server\Placement\ServerPlacementData;
use App\Enums\Node\NodeStatus;
use App\Enums\Node\Storage\StorageContentType;
use App\Enums\Server\PlacementProblem;
use App\Models\Node;
use App\Models\Storage;
use App\Services\Nodes\LiveStorageService;
use App\Services\Nodes\StorageCapacityService;
use App\Support\NameList;
use Illuminate\Support\Collection;
use Spatie\LaravelData\DataCollection;

/**
 * Picks the node, storage and network for a new server when the caller did not.
 *
 * An integration selling "a 2 GB server in Frankfurt" knows the region and the size, not
 * which host has room. Given tags it tries every node carrying all of them (every node, for an
 * empty list), emptiest first by memory, and takes the first that has a KVM storage with space
 * for the disk and a network with enough free addresses. Given a node it only fills in whichever
 * of the storage and network was left out.
 *
 * A bridge's own network, untagged or its default VLAN, is what the operator set for servers
 * that don't name one, so it goes first. When only VLANs have the addresses, one is taken, and
 * between several the caller has to choose: which of two customer networks a server belongs on
 * isn't the panel's to guess.
 *
 * The result goes back through the create request's validation like any hand-picked placement,
 * so the capacity rules stay the last word. This only has to make a sensible first choice.
 */
class ServerPlacementResolver
{
    /** How many nodes a refusal names. */
    private const NODES_NAMED = 3;

    public function __construct(
        private LiveStorageService $liveStorage,
        private StorageCapacityService $capacity,
        private ServerNetworkChoices $networks,
    ) {}

    /**
     * @param  list<string>|null  $tags  Null when the caller named a node.
     * @param  bool  $keepsToBridge  The caller asked for the bridge's own network, not for a pick.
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
        bool $keepsToBridge = false,
    ): ServerPlacementData {
        /** @var Collection<int, string> $full  why the others can't take the CPU and memory */
        $full = collect();
        $candidates = $nodeId !== null
            ? Node::query()->whereKey($nodeId)->get()
            : $this->nodesWithRoom($tags, $cpu, $memory, $full);

        /** @var Collection<int, ServerPlacementData> $refused */
        $refused = collect();

        foreach ($candidates as $node) {
            $placement = $this->placeOn($node, $storageId, $networkInterfaceId, $disk, $ipv4Count, $ipv6Count, $vlanTag, $keepsToBridge);

            if ($placement->isComplete()) {
                return $placement;
            }

            $refused->push($placement);
        }

        // Better one that only needs an answer than one that can't take the server at all.
        $best = $refused->first(fn (ServerPlacementData $placement): bool => $placement->problem === PlacementProblem::NETWORK_NOT_CHOSEN);

        if ($best !== null) {
            return $best;
        }

        return $nodeId !== null && $refused->isNotEmpty()
            ? $refused->sole()
            : $this->nowhere($refused, $full, $tags ?? []);
    }

    private function placeOn(
        Node $node,
        ?int $storageId,
        ?int $networkInterfaceId,
        int $disk,
        int $ipv4Count,
        int $ipv6Count,
        ?int $vlanTag,
        bool $keepsToBridge,
    ): ServerPlacementData {
        $storage = $this->storageFor($node, $storageId, $disk);
        $networks = $this->networks->on($node, $ipv4Count, $ipv6Count, $networkInterfaceId);

        $asked = $networks
            ->filter(fn (ServerNetworkData $network): bool => $networkInterfaceId === null || $network->networkInterfaceId === $networkInterfaceId)
            ->filter(fn (ServerNetworkData $network): bool => match (true) {
                $vlanTag !== null => $network->effectiveVlanTag === $vlanTag,
                $keepsToBridge => $network->vlanTag === null,
                default => true,
            });
        $enough = $asked->filter(fn (ServerNetworkData $network): bool => $network->hasEnough);
        $network = $enough->first(fn (ServerNetworkData $network): bool => $network->vlanTag === null || $vlanTag !== null)
            ?? ($enough->count() === 1 ? $enough->first() : null);

        $problem = match (true) {
            $storage === null => PlacementProblem::NO_STORAGE,
            $asked->isEmpty() => PlacementProblem::NO_NETWORK,
            $enough->isEmpty() => PlacementProblem::NO_ADDRESSES,
            $network === null => PlacementProblem::NETWORK_NOT_CHOSEN,
            default => null,
        };

        return new ServerPlacementData(
            nodeId: $node->id,
            storageId: $storage,
            network: $network,
            networks: ServerNetworkData::collect($networks->all(), DataCollection::class),
            problem: $problem,
            message: $problem === null ? null : $this->describe($problem, $node, $enough, $vlanTag),
        );
    }

    /** @param  Collection<int, ServerNetworkData>  $enough */
    private function describe(PlacementProblem $problem, Node $node, Collection $enough, ?int $vlanTag): string
    {
        $replace = ['node' => $node->display_name, 'tag' => $vlanTag];

        return match (true) {
            $problem === PlacementProblem::NO_STORAGE => __('No storage on :node has room for the disk.', $replace),
            $problem === PlacementProblem::NO_NETWORK && $vlanTag !== null => __('No network interface on :node has VLAN :tag.', $replace),
            $problem === PlacementProblem::NO_NETWORK => __('No network interface on :node takes servers automatically.', $replace),
            $problem === PlacementProblem::NO_ADDRESSES && $vlanTag !== null => __('VLAN :tag on :node doesn\'t have enough free addresses.', $replace),
            $problem === PlacementProblem::NO_ADDRESSES => __('No network on :node has enough free addresses.', $replace),
            default => __('Choose a network. On :node, :networks have enough free addresses.', [
                ...$replace,
                'networks' => $this->nameNetworks($enough),
            ]),
        };
    }

    /** @param  Collection<int, ServerNetworkData>  $networks */
    private function nameNetworks(Collection $networks): string
    {
        $isOneBridge = $networks->unique('networkInterfaceId')->count() === 1;

        return NameList::join($networks->map(fn (ServerNetworkData $network) => $isOneBridge
            ? __('VLAN :tag', ['tag' => $network->vlanTag])
            : __('VLAN :tag (:interface)', ['tag' => $network->vlanTag, 'interface' => $network->networkInterfaceName])));
    }

    /**
     * @param  Collection<int, ServerPlacementData>  $refused  The nodes with the vCPUs and memory, emptiest first.
     * @param  Collection<int, string>  $full  What each of the others lacks.
     * @param  list<string>  $tags
     */
    private function nowhere(Collection $refused, Collection $full, array $tags): ServerPlacementData
    {
        $why = $refused->map(fn (ServerPlacementData $placement): ?string => $placement->message)->concat($full)->take(self::NODES_NAMED);

        return new ServerPlacementData(
            nodeId: null,
            storageId: null,
            network: null,
            networks: ServerNetworkData::collect([], DataCollection::class),
            problem: $refused->first()?->problem,
            message: collect([
                match (true) {
                    $tags === [] => __('No node has room for this server.'),
                    $why->isEmpty() => __('No node has these tags.'),
                    default => __('No node with these tags has room for this server.'),
                },
                ...$why,
            ])->join(' '),
        );
    }

    /**
     * Nodes carrying every tag that can take the server's CPU and memory, emptiest first.
     *
     * Memory is counted against what is already allocated, which is stricter than the
     * hand-picked path's per-request check: a scheduler that only asked "is this server smaller
     * than the node" would keep filling the first node forever.
     *
     * @param  Collection<int, string>  $full  is given what each of the others lacks
     * @return Collection<int, Node>
     */
    private function nodesWithRoom(?array $tags, int $cpu, int $memory, Collection $full): Collection
    {
        if ($tags === null) {
            return collect();
        }

        $query = Node::query();

        foreach ($tags as $tag) {
            $query->whereJsonContains('tags', $tag);
        }

        return $query
            ->withSum('servers as allocated_memory', 'memory')
            ->withSum('servers as allocated_cpu', 'cpu')
            ->get()
            ->map(function (Node $node) {
                $ceiling = $node->memoryCeiling();

                return [
                    'node' => $node,
                    'ceiling' => $ceiling,
                    'free' => $ceiling - (int) $node->getAttribute('allocated_memory'),
                ];
            })
            ->sortByDesc(fn (array $candidate) => $candidate['ceiling'] > 0 ? $candidate['free'] / $candidate['ceiling'] : 0)
            ->filter(function (array $candidate) use ($cpu, $memory, $full) {
                $lacks = $this->lacks($candidate['node'], $cpu, hasMemory: $memory <= $candidate['free']);

                if ($lacks !== null) {
                    $full->push($lacks);
                }

                return $lacks === null;
            })
            ->pluck('node')
            ->values();
    }

    /** What keeps a node from being picked at all, or null. */
    private function lacks(Node $node, int $cpu, bool $hasMemory): ?string
    {
        $replace = ['node' => $node->display_name];

        return match (true) {
            // It's being drained, and placement is how most servers arrive.
            ! $node->is_accepting_servers => __(':node takes no new servers.', $replace),
            $node->currentStatus() === NodeStatus::UNREACHABLE => __(':node is unreachable.', $replace),
            $cpu > $node->cpu_count, ! $this->hasCpuRoom($node, $cpu) => $hasMemory
                ? __(':node doesn\'t have enough free vCPUs.', $replace)
                : __(':node doesn\'t have enough free vCPUs or memory.', $replace),
            ! $hasMemory => __(':node doesn\'t have enough free memory.', $replace),
            default => null,
        };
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
            ->filter(fn (Storage $storage): bool => $this->capacity->rejects($node, $storage, $disk) === null)
            ->map(fn (Storage $storage): array => [
                'id' => $storage->id,
                'holds_backups' => $storage->stores(StorageContentType::BACKUPS),
                'free' => $this->liveStorage->freeForConvoy($node, $storage),
            ])
            ->sortBy([['holds_backups', 'asc'], ['free', 'desc']]);

        return $storages->first()['id'] ?? null;
    }
}
