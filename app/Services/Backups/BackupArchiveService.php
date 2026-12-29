<?php

namespace App\Services\Backups;

use App\Data\Server\Proxmox\Backup\BackupData;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Backup\BackupDeletionRefusedException;
use App\Exceptions\Service\Backup\BackupStorageUnavailableException;
use App\Models\Backup;
use App\Models\Node;
use App\Models\Storage;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxBackupClient;
use App\Services\Servers\GuestIdentityService;
use App\Support\Backups\BackupContents;
use App\Support\Backups\BackupLocation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The archives behind the panel's backups: finds the one a backup stands for, and deletes it.
 *
 * An archive is only a backup's when its whole name is the one Proxmox logged for it. The VMID
 * alone says little: nodes outside a cluster each have a VM 100, and can write to one storage.
 */
class BackupArchiveService
{
    /** How far a node's clock may be from the panel's when a backup is matched by its time. */
    private const CLOCK_TOLERANCE_SECONDS = 120;

    /** How long a request waits for Proxmox to delete an archive before leaving it to a job. */
    private const DELETE_WAIT_SECONDS = 15;

    public function __construct(
        private ProxmoxBackupClient $client,
        private ProxmoxTaskWatcher $tasks,
    ) {}

    /**
     * The archive, on whichever node has it: the server's own first, then the others that use
     * the backup's storage. A server that moved leaves its backups behind.
     *
     * @return ?BackupLocation null when it is on none of them
     *
     * @throws BackupStorageUnavailableException when one that may have it can't be read
     */
    public function locate(Backup $backup): ?BackupLocation
    {
        $failure = null;

        foreach ($this->nodesOf($backup) as $node) {
            try {
                $archives = $this->archivesOn($node, $backup->storage, $this->vmidOf($backup));
            } catch (RequestException|ConnectionException $e) {
                if (! $this->isWithoutStorage($e)) {
                    $failure ??= $e;
                }

                continue;
            }

            $archive = $this->pick($node, $backup, $archives);

            if ($archive !== null) {
                return new BackupLocation($node, $archive);
            }

            if ($this->shouldBeListed($backup) && $this->listsNothing($node, $backup->storage, $archives)) {
                $failure ??= BackupStorageUnavailableException::listsNothing($backup->storage->name);

                continue;
            }

            // Every node reads the same files on a shared storage.
            if ($backup->storage->is_pve_shared) {
                return null;
            }
        }

        if ($failure !== null) {
            throw $this->unavailable($backup, $failure);
        }

        return null;
    }

    /**
     * The archive to delete. One that a backup server doesn't list is asked for by its name, and
     * the server then says whether it has it.
     *
     * @return ?BackupLocation null when there is nothing to delete
     *
     * @throws BackupStorageUnavailableException
     */
    public function locateToDelete(Backup $backup): ?BackupLocation
    {
        if (! $this->mayBeUnlisted($backup)) {
            return $this->locate($backup);
        }

        try {
            return $this->locate($backup) ?? $this->locateByName($backup);
        } catch (BackupStorageUnavailableException $e) {
            return $e->listsNothing ? $this->locateByName($backup) : throw $e;
        }
    }

    /**
     * Whether an archive can be there without being listed: a backup server leaves out the
     * backups of other users.
     */
    public function mayBeUnlisted(Backup $backup): bool
    {
        return $backup->storage->pve_type === 'pbs' && $backup->file_name !== null;
    }

    /**
     * The archive as one node reads it, or null when that node can't.
     *
     * The backup's own storage comes first. A server that moved to a node of its own finds it on
     * another storage of that node when both use the same NFS share or backup server.
     *
     * @throws BackupStorageUnavailableException
     */
    public function locateOn(Node $node, Backup $backup): ?BackupLocation
    {
        $failure = null;

        $storages = $node->storages()->get()
            ->filter(fn (Storage $storage): bool => $storage->id === $backup->storage_id || $storage->stores_backups)
            ->sortBy(fn (Storage $storage): int => $storage->id === $backup->storage_id ? 0 : 1);

        foreach ($storages as $storage) {
            $isOwn = $storage->id === $backup->storage_id;

            // Only the backup's own storage can tell which archive is meant without its name.
            if (! $isOwn && $backup->file_name === null) {
                continue;
            }

            try {
                $archives = $this->archivesOn($node, $storage, $this->vmidOf($backup));
            } catch (RequestException|ConnectionException $e) {
                if ($isOwn && ! $this->isWithoutStorage($e)) {
                    $failure = $e;
                }

                continue;
            }

            $archive = $this->pick($node, $backup, $archives);

            if ($archive !== null && ($isOwn || $archive->size === (int) $backup->size)) {
                return new BackupLocation($node, $archive);
            }

            if ($isOwn && $this->shouldBeListed($backup) && $this->listsNothing($node, $storage, $archives)) {
                $failure = BackupStorageUnavailableException::listsNothing($storage->name);
            }
        }

        if ($failure !== null) {
            throw $this->unavailable($backup, $failure);
        }

        return null;
    }

    /**
     * Protects the archive in Proxmox while its backup is locked, so that no retention rule of
     * the storage or the backup server deletes it.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function setProtected(BackupLocation $location, bool $isProtected): void
    {
        if ($location->archive->isProtected === $isProtected) {
            return;
        }

        try {
            $this->client->setNode($location->node)->setProtected($location->archive, $isProtected);
        } catch (RequestException $e) {
            // A plugin's storage or an old backup server. The panel's own lock works without it.
            if (preg_match("/attribute 'protected' is not supported|support feature 'protected'/i", $e->getMessage()) !== 1) {
                throw $e;
            }
        }
    }

    /**
     * Asks Proxmox to delete the archive. The panel's own protection of a locked backup goes
     * first, which matters when a server is deleted with all of its backups.
     *
     * @return string UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function startDeletion(Backup $backup, BackupLocation $location): string
    {
        if ($backup->is_locked) {
            // When this is refused so is the deletion, which then says why.
            rescue(fn () => $this->setProtected($location, false), report: false);
        }

        return $this->client->setNode($location->node)->delete($location->archive);
    }

    /**
     * Deletes the archive and sees it through.
     *
     * @return ?string the task's UPID when it still runs after {@see self::DELETE_WAIT_SECONDS}
     *
     * @throws BackupStorageUnavailableException
     * @throws BackupDeletionRefusedException when Proxmox didn't delete it
     */
    public function delete(Backup $backup, BackupLocation $location): ?string
    {
        try {
            $upid = $this->startDeletion($backup, $location);
        } catch (RequestException $e) {
            throw new BackupDeletionRefusedException($e->getMessage());
        } catch (ConnectionException $e) {
            throw new BackupStorageUnavailableException($location->archive->storage(), $e);
        }

        $task = $this->tasks->await($location->node, $upid, self::DELETE_WAIT_SECONDS);

        if ($task === null) {
            return $upid;
        }

        $reason = $this->tasks->failureReason($task);

        if ($reason !== null && ! $this->wasGone($backup, $reason)) {
            throw new BackupDeletionRefusedException($reason);
        }

        return null;
    }

    /**
     * Whether a deletion failed because something else had deleted the archive first.
     *
     * @throws BackupStorageUnavailableException
     */
    public function wasGone(Backup $backup, string $reason): bool
    {
        // removing backup snapshot "…/vm/101/2026-12-24T05:06:41Z" failed - No such file or directory
        // unable to read "…/vm/101/owner" - No such file or directory (the guest's last one is gone, and
        // the storage's user may delete only their own backups)
        if (preg_match('/(?:removing backup snapshot .+|unable to read ".+\/owner") .*No such file or directory/i', $reason) === 1) {
            return true;
        }

        // Not being listed says nothing there, so any other reason is a refusal.
        return ! $this->mayBeUnlisted($backup) && $this->locate($backup) === null;
    }

    /**
     * The one archive that can be this backup's, by its guest and the time it was written.
     *
     * For a backup without a name on record: finished before the panel could read a backup
     * server's archive names, or logged in words it doesn't know. More than one candidate, or one
     * of another guest with the same VMID, is no answer.
     *
     * @param  Collection<int, BackupData>  $archives
     */
    public function identify(Node $node, Backup $backup, Collection $archives): ?BackupData
    {
        $candidates = $this->candidates($backup, $archives);

        if ($backup->server->smbios_uuid === null || $candidates->count() !== 1) {
            return null;
        }

        try {
            $config = $this->client->setNode($node)->getArchivedConfig($candidates->first()->volumeId);
        } catch (RequestException|ConnectionException $e) {
            Log::warning('Could not read whose backup an archive is.', [
                'backup' => $backup->uuid,
                'archive' => $candidates->first()->volumeId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        $uuid = GuestIdentityService::uuidIn(BackupContents::valuesOf($config));

        return $uuid !== null && $backup->server->hasHadGuest($uuid) ? $candidates->first() : null;
    }

    /**
     * Archives of the backup's guest from the time it was written that no other backup has.
     *
     * @param  Collection<int, BackupData>  $archives
     * @return Collection<int, BackupData>
     */
    public function candidates(Backup $backup, Collection $archives): Collection
    {
        $vmid = $this->vmidOf($backup);
        $from = $backup->created_at->subSeconds(self::CLOCK_TOLERANCE_SECONDS);
        $until = ($backup->completed_at ?? now())->addSeconds(self::CLOCK_TOLERANCE_SECONDS);

        $candidates = $archives->filter(fn (BackupData $archive): bool => $archive->isComplete()
            && ($archive->vmid ?? $vmid) === $vmid
            && $archive->createdAt !== null
            && $archive->createdAt->between($from, $until));

        $known = Backup::query()
            ->where('storage_id', $backup->storage_id)
            ->whereIn('file_name', $candidates->pluck('filename'))
            ->pluck('file_name');

        return $candidates->whereNotIn('filename', $known)->values();
    }

    /**
     * @return Collection<int, BackupData>
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function archivesOn(Node $node, Storage $storage, ?int $vmid = null): Collection
    {
        return $this->client->setNode($node)->getBackups($storage, $vmid);
    }

    /** The guest the archive was made of, which had another VMID if the server moved since. */
    public function vmidOf(Backup $backup): int
    {
        return ($backup->file_name === null ? null : BackupData::vmidOf($backup->file_name)) ?? $backup->server->vmid;
    }

    /**
     * Nodes that may have the archive, the server's own first.
     *
     * @return Collection<int, Node>
     */
    private function nodesOf(Backup $backup): Collection
    {
        $current = $backup->server->node;
        $nodes = $backup->storage->nodes()->orderBy('nodes.id')->get();

        // Without a node to use it, the storage was removed from Proxmox. The server's node says
        // for certain.
        return $nodes->isEmpty()
            ? collect([$current])
            : $nodes->sortBy(fn (Node $node): int => $node->id === $current->id ? 0 : 1)->values()->toBase();
    }

    /** @param  Collection<int, BackupData>  $archives */
    private function pick(Node $node, Backup $backup, Collection $archives): ?BackupData
    {
        if ($backup->file_name !== null) {
            return $archives->firstWhere('filename', $backup->file_name);
        }

        $archive = $this->identify($node, $backup, $archives);

        if ($archive !== null) {
            $backup->update(['file_name' => $archive->filename, 'size' => $archive->size]);
        }

        return $archive;
    }

    /**
     * Whether a backup server lists no backups at all, of any guest. It does that for a user who
     * doesn't own them instead of refusing, so it says nothing about whether they are there.
     *
     * @param  Collection<int, BackupData>  $archives  what it listed for one guest
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    private function listsNothing(Node $node, Storage $storage, Collection $archives): bool
    {
        return $archives->isEmpty()
            && $storage->pve_type === 'pbs'
            && $this->archivesOn($node, $storage)->isEmpty();
    }

    /** One that failed or still runs has no archive to miss. */
    private function shouldBeListed(Backup $backup): bool
    {
        return $backup->completed_at !== null && $backup->error_code === null;
    }

    private function unavailable(Backup $backup, Throwable $failure): BackupStorageUnavailableException
    {
        return $failure instanceof BackupStorageUnavailableException
            ? $failure
            : new BackupStorageUnavailableException($backup->storage->name, $failure);
    }

    /**
     * The archive by its name, on the first node that still has the storage. Null when none has.
     *
     * @throws BackupStorageUnavailableException
     */
    private function locateByName(Backup $backup): ?BackupLocation
    {
        foreach ($this->nodesOf($backup) as $node) {
            try {
                $this->archivesOn($node, $backup->storage, $this->vmidOf($backup));
            } catch (RequestException|ConnectionException $e) {
                if ($this->isWithoutStorage($e)) {
                    continue;
                }

                throw $this->unavailable($backup, $e);
            }

            return new BackupLocation($node, BackupData::named($backup->storage->name, (string) $backup->file_name));
        }

        return null;
    }

    /** Proxmox has no such storage on the node, as opposed to one it can't reach. */
    public function isWithoutStorage(RequestException|ConnectionException $e): bool
    {
        return preg_match("/storage '[^']*' (does not exist|is not available on node)/i", $e->getMessage()) === 1;
    }
}
