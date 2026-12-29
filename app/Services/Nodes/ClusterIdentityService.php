<?php

namespace App\Services\Nodes;

use App\Data\Cluster\StorageResourceData;
use App\Enums\Cluster\ClusterFlagReason;
use App\Exceptions\Proxmox\RequestException as ConvoyRequestException;
use App\Models\Backup;
use App\Models\Cluster;
use App\Models\Node;
use App\Models\Server;
use App\Models\ServerDisk;
use App\Models\Storage;
use App\Models\StorageToNode;
use App\Services\Proxmox\Cluster\ProxmoxClusterStatusClient;
use App\Services\Proxmox\Node\ProxmoxCertificateClient;
use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Resolves which storage scope a node is in, and moves it when the host says
 * it changed.
 *
 * Two signals, asked in order, each covering the other's blind spot:
 *
 * 1. **Is the node in a cluster at all?** The presence of a `type=cluster` row
 *    in `/cluster/status` -- live corosync state. Without it the node is
 *    standalone and gets a singleton scope keyed to itself, *never* to its
 *    certificate: a node separated from a cluster without a reinstall still
 *    carries the old cluster's CA, and keying by it would glue the node back
 *    onto the cluster it left.
 * 2. **Which cluster?** The cluster CA's fingerprint. The name is a label two
 *    unrelated clusters routinely share; the CA cannot be shared and does not
 *    change when members come and go, so it is fetched only when something
 *    suggests the answer moved -- steady-state polls cost no extra request.
 *
 * Re-homing fails toward under-offering. A node that joins a scope brings its
 * singleton storages with it (that is also how v4's per-node rows converge
 * into one definition after the upgrade). A node that *leaves* a cluster takes
 * its own disks, and a shared storage only when Proxmox still lists it there as
 * available, such as an NFS share or a backup server. The other pools belong to
 * the cluster, and a node that cannot prove it reaches them must not be offered
 * them.
 *
 * The one identity even a certificate can fake -- a dirty-separated node
 * re-clustered without regenerating certs shares its old cluster's CA -- is
 * caught by the member tripwire: a reported member set with no overlap at all
 * with the stored one flags the cluster row for a human instead of silently
 * rewriting it.
 */
class ClusterIdentityService
{
    public function __construct(
        private ProxmoxClusterStatusClient $clusterStatus,
        private ProxmoxCertificateClient $certificates,
        private ConnectionInterface $connection,
        private NodeQuorumService $quorum,
    ) {}

    /**
     * The node's scope as the host reports it right now. Falls back to the
     * previously known scope when the host refuses to say, which is a failure
     * of this lookup and not of the node.
     *
     * @param  ?Collection<int, StorageResourceData>  $storages  what the node itself lists right
     *                                                           now, when the caller knows
     *
     * @throws ConnectionException when Proxmox doesn't answer. The call goes through pvedaemon,
     *                             like everything that changes a server, so then nothing works.
     */
    public function resolve(Node $node, ?Collection $storages = null): ?Cluster
    {
        try {
            $status = $this->clusterStatus->setNode($node)->getStatus();
        } catch (ConvoyRequestException $e) {
            // pveproxy's own codes for a pvedaemon it got no answer from.
            if ($e->response->status() >= 595 && $e->response->status() <= 599) {
                throw new ConnectionException($e->getMessage(), previous: $e);
            }

            return $node->cluster;
        } catch (GuzzleRequestException) {
            return $node->cluster;
        }

        $this->quorum->record($node, $status);

        return $status->clusterName === null
            ? $this->resolveStandalone($node, $storages ?? collect())
            : $this->resolveClustered($node, $status->clusterName, $status->memberNames);
    }

    /** @param  Collection<int, StorageResourceData>  $storages */
    private function resolveStandalone(Node $node, Collection $storages): Cluster
    {
        $current = $node->cluster;

        if ($current !== null && $current->isStandalone()) {
            // The label lingers when the singleton was minted by the upgrade
            // migration from an old `cluster_name`; the host has now said
            // plainly that it is standalone.
            if ($current->name !== null || $current->member_names !== [$node->name]) {
                $current->forceFill(['name' => null, 'member_names' => [$node->name]])->save();
            }

            return $current;
        }

        return $this->rehome($node, Cluster::create([
            'fingerprint' => null,
            'name' => null,
            'member_names' => [$node->name],
        ]), $storages
            ->filter(fn (StorageResourceData $storage): bool => $storage->shared && $storage->status === 'available')
            ->map(fn (StorageResourceData $storage): string => $storage->name)
            ->values()
            ->all());
    }

    /**
     * @param  array<int, string>  $memberNames
     */
    private function resolveClustered(Node $node, string $clusterName, array $memberNames): ?Cluster
    {
        $current = $node->cluster;

        // Steady state: same cluster row, same label, members still overlap.
        // No certificate fetch -- identity questions only get asked when
        // something suggests the answer moved.
        if (
            $current !== null
            && ! $current->isStandalone()
            && $current->name === $clusterName
            && ! $this->isDisjoint($current->member_names, $memberNames)
        ) {
            $this->adoptReport($current, $clusterName, $memberNames);

            return $current;
        }

        try {
            $fingerprint = $this->certificates->setNode($node)->getClusterCaFingerprint();
        } catch (ConvoyRequestException|GuzzleRequestException|ConnectionException) {
            $fingerprint = null;
        }

        // Could not identify the cluster (lookup failed, or no CA row). The
        // previous answer stands; a node never resolved stays unresolved until
        // a poll can identify it.
        if ($fingerprint === null) {
            return $current;
        }

        // Two members polled at once must not each make a row for the cluster.
        return Cache::lock("cluster-ca:{$fingerprint}", 30)->block(10, function () use ($node, $current, $fingerprint, $clusterName, $memberNames) {
            $cluster = $this->clusterReporting($node, $fingerprint, $clusterName, $memberNames);

            // Its own row, with not one member in common. That is for an admin
            // to look at, so it stays where it is and the row is flagged.
            if ($cluster === null && $current?->fingerprint === $fingerprint
                && $this->isDisjoint($current->member_names, $memberNames)) {
                $cluster = $current;
            }

            if ($cluster === null) {
                $cluster = Cluster::create([
                    'fingerprint' => $fingerprint,
                    'name' => $clusterName,
                    'member_names' => $memberNames,
                ]);
            } else {
                $this->adoptReport($cluster, $clusterName, $memberNames);
            }

            return $node->cluster_id === $cluster->id
                ? $cluster
                : $this->rehome($node, $cluster);
        });
    }

    /**
     * The recorded cluster a report is about, or null when it is a new one.
     *
     * The CA says which clusters it can be, and not which of them it is: a
     * node separated from a cluster without a reinstall founds its next one on
     * the same CA. So the members have to match too. A cluster that changed
     * its name counts only when it still has another node of the row in it, or
     * the row has no other: a separated node lists itself, which its old row
     * does as well.
     *
     * @param  array<int, string>  $memberNames
     */
    private function clusterReporting(Node $node, string $fingerprint, string $clusterName, array $memberNames): ?Cluster
    {
        return Cluster::query()
            ->where('fingerprint', $fingerprint)
            ->orderBy('id')
            ->get()
            ->sortByDesc(fn (Cluster $cluster): bool => $cluster->name === $clusterName)
            ->first(function (Cluster $cluster) use ($node, $clusterName, $memberNames) {
                if ($this->isDisjoint($cluster->member_names, $memberNames)) {
                    return false;
                }

                $peers = $cluster->nodes()->whereKeyNot($node->id)->pluck('name');

                return $cluster->name === $clusterName
                    || $peers->isEmpty()
                    || $peers->intersect($memberNames)->isNotEmpty();
            });
    }

    /**
     * Settle a flagged cluster after an admin confirmed the members it reports.
     *
     * When every node Convoy has in it is one of them, they are the recorded
     * members from here on. When some aren't, two clusters ended up in one
     * row, so the nodes that reported get a row of their own and the rest keep
     * this one.
     *
     * Clearing the flag alone would not last: the next poll would compare the
     * same sets and raise it again.
     */
    public function confirmMembers(Cluster $cluster): void
    {
        $reported = array_values($cluster->flag_properties['reported'] ?? []);

        $this->connection->transaction(function () use ($cluster, $reported) {
            [$confirmed, $others] = $cluster->nodes()->get()
                ->partition(fn (Node $node): bool => in_array($node->name, $reported, true));

            $isSplit = $confirmed->isNotEmpty() && $others->isNotEmpty();
            $name = $cluster->flag_properties['reported_name'] ?? $cluster->name;

            if ($isSplit) {
                $separate = Cluster::create([
                    'fingerprint' => $cluster->fingerprint,
                    'name' => $name,
                    'member_names' => $reported,
                ]);

                $confirmed->each(fn (Node $node): Cluster => $this->rehome($node, $separate));
            } elseif ($reported !== []) {
                $cluster->forceFill(['name' => $name, 'member_names' => $reported]);
            }

            $cluster->clearFlag();
            $cluster->save();
        });
    }

    /**
     * Record what the poll reported on the cluster row -- unless the member
     * set is disjoint from the stored one, which is the tripwire: either every
     * member was renamed at once, or two clusters share a CA (a separated node
     * re-clustered on the old certificate). Both deserve a human, so the row
     * is flagged and the stored members stand as evidence. The flag clears
     * itself once a report overlaps the stored members again.
     */
    private function adoptReport(Cluster $cluster, string $clusterName, array $memberNames): void
    {
        if ($this->isDisjoint($cluster->member_names, $memberNames)) {
            $cluster->raiseFlag(ClusterFlagReason::DISJOINT_MEMBERS, [
                'reported' => $memberNames,
                'reported_name' => $clusterName,
                'recorded' => $cluster->member_names ?? [],
            ]);

            return;
        }

        $cluster->clearFlag();

        if ($cluster->name !== $clusterName || $cluster->member_names !== $memberNames) {
            $cluster->forceFill(['name' => $clusterName, 'member_names' => $memberNames])->save();
        }
    }

    /**
     * @param  ?array<int, string>  $stored
     * @param  array<int, string>  $reported
     */
    private function isDisjoint(?array $stored, array $reported): bool
    {
        if ($stored === null || $stored === [] || $reported === []) {
            return false;
        }

        return array_intersect($stored, $reported) === [];
    }

    /**
     * Move the node into its newly resolved scope.
     *
     * A singleton's storages come along and merge by name -- the node was the
     * scope, so its registrations are its own to carry (this is what folds
     * v4's per-node rows into one definition per cluster on the first poll
     * after upgrading). Leaving a *cluster* carries its local storages, which
     * are the node's own disks, and the shared ones it is known to still reach.
     * The node's links to the rest are severed. An emptied singleton row is
     * deleted.
     *
     * @param  list<string>  $stillReached  names of shared storages the node has after leaving
     */
    private function rehome(Node $node, Cluster $cluster, array $stillReached = []): Cluster
    {
        $previous = $node->cluster;

        $this->connection->transaction(function () use ($node, $cluster, $previous, $stillReached) {
            $node->forceFill(['cluster_id' => $cluster->id])->save();
            // The one read above is the scope it left, and the rest of the poll goes by this one.
            $node->setRelation('cluster', $cluster);

            if ($previous === null) {
                return;
            }

            if ($previous->isStandalone()) {
                $previous->storages()
                    ->get()
                    ->each(fn (Storage $storage) => $this->mergeIntoScope($storage, $cluster));
            } else {
                $previous->storages()
                    ->where(fn (Builder $query) => $query
                        ->where('is_pve_shared', false)
                        ->orWhereIn('name', $stillReached))
                    ->whereHas('nodes', fn (Builder $query) => $query->whereKey($node->id))
                    ->get()
                    ->each(fn (Storage $storage) => $this->takeStorage($storage, $node, $cluster));

                StorageToNode::query()
                    ->where('node_id', $node->id)
                    ->whereIn('storage_id', $previous->storages()->select('id'))
                    ->delete();
            }

            if (
                $previous->isStandalone()
                && ! $previous->nodes()->exists()
                && ! $previous->storages()->exists()
            ) {
                $previous->delete();
            }
        });

        return $cluster;
    }

    /**
     * Give a node that left its cluster its own record of a storage: the
     * settings it had there, the last reading of it, and everything on it that
     * belongs to the node's servers.
     */
    private function takeStorage(Storage $storage, Node $node, Cluster $cluster): void
    {
        $settings = $storage->settingsOn($node);

        $own = $cluster->storages()->where('name', $storage->name)->first();

        if ($own === null) {
            $own = $storage->replicate()->forceFill(['cluster_id' => $cluster->id, ...$settings]);
            $own->save();
        }

        $servers = $node->servers()->select('id');

        ServerDisk::query()->where('storage_id', $storage->id)->whereIn('server_id', $servers)->update(['storage_id' => $own->id]);
        Backup::query()->where('storage_id', $storage->id)->whereIn('server_id', $servers)->update(['storage_id' => $own->id]);
        $node->servers()->where('storage_id', $storage->id)->update(['storage_id' => $own->id]);

        $link = StorageToNode::query()->where('node_id', $node->id);

        if ((clone $link)->where('storage_id', $own->id)->exists()) {
            (clone $link)->where('storage_id', $storage->id)->delete();
        } else {
            (clone $link)->where('storage_id', $storage->id)->update(['storage_id' => $own->id]);
        }

        $own->setSettingsOn($node, $settings);

        // The cluster has no other node with it, so there is nothing it is a
        // definition of any more.
        if (
            ! $storage->nodes()->exists()
            && ! $storage->servers()->exists()
            && ! $storage->serverDisks()->exists()
            && ! $storage->backups()->exists()
        ) {
            $storage->delete();
        }
    }

    /**
     * Move one storage definition into a scope, folding it into the scope's
     * same-named definition when one exists: everything referencing the
     * arriving row is re-pointed at the established one, links move without
     * ever duplicating a (storage, node) pair, and the arriving row is
     * deleted. A local storage is a different disk on every node, so the
     * arriving nodes keep the settings theirs had.
     */
    private function mergeIntoScope(Storage $arriving, Cluster $cluster): void
    {
        /** @var ?Storage $established */
        $established = $cluster->storages()->where('name', $arriving->name)->first();

        if ($established === null) {
            $arriving->forceFill(['cluster_id' => $cluster->id])->save();

            return;
        }

        // ISOs are deliberately absent: a library entry names no storage any
        // more, so there is nothing to re-point when two storages turn out to
        // be the same one.
        foreach ([Server::class, Backup::class, ServerDisk::class] as $model) {
            $model::query()
                ->where('storage_id', $arriving->id)
                ->update(['storage_id' => $established->id]);
        }

        $isLocal = $arriving->isLocal() || $established->isLocal();
        $settings = $arriving->nodes()->get()->map(fn (Node $node): array => [$node, $arriving->settingsOn($node)]);

        $establishedNodeIds = StorageToNode::query()
            ->where('storage_id', $established->id)
            ->pluck('node_id');

        StorageToNode::query()
            ->where('storage_id', $arriving->id)
            ->whereIn('node_id', $establishedNodeIds)
            ->delete();

        StorageToNode::query()
            ->where('storage_id', $arriving->id)
            ->update(['storage_id' => $established->id]);

        $arriving->delete();

        if ($isLocal) {
            $settings->each(fn (array $own) => $established->setSettingsOn(...$own));
        }
    }
}
