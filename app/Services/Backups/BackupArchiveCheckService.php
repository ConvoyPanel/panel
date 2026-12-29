<?php

namespace App\Services\Backups;

use App\Data\Server\Proxmox\Backup\BackupData;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Storage;
use App\Support\Backups\BackupLocation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

/**
 * Compares a storage's finished backups with the archives Proxmox lists there.
 *
 * One without an archive is marked missing rather than deleted: an unmounted share looks the same,
 * and the next check takes the mark off again. Nothing is marked unless every node that could have
 * the archive answered.
 */
class BackupArchiveCheckService
{
    /** Archives of one storage whose config is read per check, for backups from before Convoy did. */
    private const IDENTITIES_PER_CHECK = 50;

    private int $identitiesLeft = 0;

    public function __construct(
        private BackupArchiveService $archives,
        private BackupIdentityService $identity,
    ) {}

    public function check(Storage $storage): void
    {
        $this->identitiesLeft = self::IDENTITIES_PER_CHECK;

        $listings = $this->listings($storage);
        $isComplete = ! $listings->contains(null);
        $listings = $listings->filter();

        if ($listings->isEmpty()) {
            return;
        }

        $located = $listings
            ->flatMap(fn (array $listing) => $listing['archives']->map(fn (BackupData $archive): BackupLocation => new BackupLocation($listing['node'], $archive)))
            ->keyBy(fn (BackupLocation $location): string => $location->archive->filename);

        $storage->backups()
            ->whereNull('error_code')
            ->whereNotNull('completed_at')
            ->with(['server', 'storage'])
            ->chunkById(500, function (Collection $backups) use ($listings, $located, $isComplete) {
                /** @var Collection<int, Backup> $backups */
                foreach ($backups as $backup) {
                    $this->checkOne($backup, $listings, $located, $isComplete);
                }
            });
    }

    /**
     * @param  Collection<int, array{node: Node, archives: Collection<int, BackupData>}>  $listings
     * @param  Collection<string, BackupLocation>  $located
     */
    private function checkOne(Backup $backup, Collection $listings, Collection $located, bool $isComplete): void
    {
        $location = $backup->file_name === null
            ? $this->identify($backup, $listings)
            : $located->get($backup->file_name);

        if ($location !== null) {
            $backup->update([
                'file_name' => $location->archive->filename,
                // Unknown until now for one that was only just identified.
                'size' => $backup->size ?: $location->archive->size,
                'missing_since' => null,
                // A server moved within its cluster, before this was recorded.
                ...($backup->storage->is_pve_shared === false ? ['node_id' => $location->node->id] : []),
            ]);

            $this->recordIdentity($backup, $location);

            // Locked before the panel protected archives, or while Proxmox didn't answer.
            if ($backup->is_locked) {
                rescue(fn () => $this->archives->setProtected($location, true));
            }

            return;
        }

        // With candidates it can't choose from, whether the archive is there stays open.
        $isOpen = $backup->file_name === null
            && $listings->contains(fn (array $listing) => $this->archives->candidates($backup, $listing['archives'])->isNotEmpty());

        if ($isComplete && ! $isOpen && $backup->missing_since === null) {
            $backup->markMissing();
        }
    }

    private function recordIdentity(Backup $backup, BackupLocation $location): void
    {
        if ($backup->guest_uuid !== null || $this->identitiesLeft <= 0) {
            return;
        }

        try {
            if ($this->identity->record($backup, $location)) {
                $this->identitiesLeft--;
            }
        } catch (RequestException) {
            // Its key is missing for example. A restore says what is wrong.
            $this->identitiesLeft--;
        } catch (ConnectionException) {
            // The others would wait out the same timeout.
            $this->identitiesLeft = 0;
        }
    }

    /** @param  Collection<int, array{node: Node, archives: Collection<int, BackupData>}>  $listings */
    private function identify(Backup $backup, Collection $listings): ?BackupLocation
    {
        foreach ($listings as $listing) {
            $archive = $this->archives->identify($listing['node'], $backup, $listing['archives']);

            if ($archive !== null) {
                return new BackupLocation($listing['node'], $archive);
            }
        }

        return null;
    }

    /**
     * What each node lists on the storage, or null for one that couldn't say. One node speaks for
     * a shared storage.
     *
     * @return Collection<int, ?array{node: Node, archives: Collection<int, BackupData>}>
     */
    private function listings(Storage $storage): Collection
    {
        $listings = [];

        foreach ($storage->nodes()->orderBy('nodes.id')->get() as $node) {
            try {
                $archives = $this->archives->archivesOn($node, $storage);
            } catch (RequestException|ConnectionException $e) {
                $listings[] = $this->archives->isWithoutStorage($e) ? ['node' => $node, 'archives' => new Collection] : null;

                continue;
            }

            if ($storage->is_pve_shared && $archives->isNotEmpty()) {
                $listings = [['node' => $node, 'archives' => $archives]];

                break;
            }

            // A backup server also lists nothing for a user who doesn't own the backups.
            $isUnclear = $storage->pve_type === 'pbs' && $archives->isEmpty();
            $listings[] = $isUnclear ? null : ['node' => $node, 'archives' => $archives];
        }

        return new Collection($listings);
    }
}
