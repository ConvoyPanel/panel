<?php

namespace App\Services\Nodes;

use App\Data\Cluster\StorageResourceData;
use App\Models\Node;
use App\Models\Storage;
use App\Models\StorageToNode;
use Illuminate\Support\Collection;

/**
 * Records what Proxmox says about the storages Convoy has registered.
 *
 * The facts split by where they are true. What a storage *is* -- its backend
 * type, its shared flag, what it may hold -- is decided cluster-wide in
 * `storage.cfg`, so those land on the definition row. How full it is, is
 * observed per mount: one shared pool reads the same everywhere, but a local
 * definition names a physically different disk on every node, so the figures
 * land on this node's (storage, node) link and never overwrite a neighbor's
 * reading.
 *
 * Content types are not merely recorded but adopted: `stores_*` is overwritten
 * from PVE's list on every poll. What a storage may hold is decided in
 * `storage.cfg` and enforced by PVE, so a separate answer in Convoy could only
 * ever agree with it or be wrong -- and being wrong meant offering an operator a
 * storage that would reject the write.
 *
 * The facts come from the `type=storage` rows of the poll's existing
 * `/cluster/resources` call, so discovery adds no request and no timeout.
 */
class StorageDiscoveryService
{
    /**
     * @param  Collection<int, StorageResourceData>  $storages  this node's rows, already filtered
     */
    public function handle(Node $node, Collection $storages): void
    {
        if ($storages->isEmpty()) {
            return;
        }

        $reported = $storages->keyBy(fn (StorageResourceData $storage): string => $storage->name);

        // Only the storages Convoy knows about. A PVE storage nobody registered
        // is not an error and not ours to create -- deciding which stores Convoy
        // may use is the operator's call, and importing silently would make it
        // Convoy's.
        $node->storages()->get()->each(function (Storage $storage) use ($node, $reported) {
            $live = $reported->get($storage->name);

            // Registered here but absent from PVE's report: leave the last known
            // values alone rather than blanking them. One poll that did not
            // mention a store is not evidence the store is gone, and wiping the
            // figures would turn a rename into "capacity unknown" everywhere.
            // (Whether the *link* should survive is the sync's question, not
            // this one -- and it only severs links this service once confirmed.)
            if ($live === null) {
                return;
            }

            $storage->forceFill([
                'pve_type' => $live->type,
                'is_pve_shared' => $live->shared,
                // The list itself is the record: what a storage can hold is read
                // off it on demand rather than projected into columns that could
                // then disagree with it.
                //
                // Left alone when the report carried no list at all. That is a
                // report that did not say, not a storage that holds nothing, and
                // overwriting with null would take the store out of every
                // allocation the panel offers until the next poll that does say.
                ...$live->content !== null ? ['pve_content' => $live->content] : [],
            ])->save();

            // `available` is PVE saying it actually read the store. Anything
            // else means the numbers beside it are not worth recording, so
            // the previous ones stand.
            if ($live->status === 'available') {
                StorageToNode::query()
                    ->where('storage_id', $storage->id)
                    ->where('node_id', $node->id)
                    ->update([
                        'discovered_total' => $live->total,
                        'discovered_used' => $live->used,
                        'discovered_at' => now(),
                        'offline_since' => null,
                    ]);
            } elseif ($storage->pivot->offline_since === null) {
                StorageToNode::query()
                    ->where('storage_id', $storage->id)
                    ->where('node_id', $node->id)
                    ->update(['offline_since' => now()]);
            }
        });
    }
}
