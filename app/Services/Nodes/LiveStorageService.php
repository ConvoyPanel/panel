<?php

namespace App\Services\Nodes;

use App\Data\Node\Storage\StorageData;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Storage;
use App\Services\Proxmox\Node\ProxmoxStorageClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

use function max;

/**
 * How much room a storage has, for everything that hands out disk space.
 *
 * Proxmox reads every storage for itself every few seconds, and the status
 * poll records those figures each minute. They are what counts. Asking the
 * node for its storages makes Proxmox touch each of them again, and one that
 * hangs keeps the worker that asked: after three of those, Proxmox can't
 * control a single server on the node. So that call is only made for a storage
 * the poll hasn't recorded yet.
 */
class LiveStorageService
{
    /** A node that didn't answer isn't asked again for this long. */
    private const FAILED_SECONDS = 300;

    public function __construct(private ProxmoxStorageClient $client) {}

    /**
     * Status keyed by storage name, asked from the node and cached briefly.
     * Empty when the node doesn't answer, so callers can fall back.
     *
     * @return Collection<string, StorageData>
     */
    public function forNode(Node $node): Collection
    {
        $key = "node:{$node->id}:live-storages";
        $storages = Cache::get($key);

        if ($storages !== null) {
            return $storages;
        }

        try {
            $storages = collect($this->client->setNode($node)->getStorages()->all())
                ->keyBy(fn (StorageData $storage): string => $storage->name);
            Cache::put($key, $storages, 15);
        } catch (RequestException|ConnectionException) {
            $storages = collect();
            Cache::put($key, $storages, self::FAILED_SECONDS);
        }

        return $storages;
    }

    public function get(Node $node, string $name): ?StorageData
    {
        return $this->forNode($node)->get($name);
    }

    /**
     * Bytes Convoy may actually allocate on this storage right now: physical
     * free − the operator's reserve buffer. Returns null when nobody can say,
     * so callers fail open rather than block.
     */
    public function freeForConvoy(Node $node, Storage $storage): ?int
    {
        $recorded = $storage->recordedCapacity($node);

        $free = match (true) {
            $recorded['at'] === null => $this->get($node, $storage->name)?->free,
            Storage::isCurrent($recorded['at']) => $recorded['total'] - $recorded['used'],
            default => null,
        };

        return $free === null
            ? null
            : max(0, $free - (int) $storage->settingsOn($node)['reserved_bytes']);
    }
}
