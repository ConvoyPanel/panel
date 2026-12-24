<?php

namespace App\Services\Servers;

use App\Actions\Server\ImportGuestAction;
use App\Data\Server\Proxmox\Activity\TaskData;
use App\Enums\Server\ImportBlockReason;
use App\Enums\Server\PowerState;
use App\Enums\Server\UncheckedGuest;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\GuestImportRefusedException;
use App\Exceptions\Service\Server\UnrecognizedLeftoverException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\ProxmoxTaskWatcher;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use App\Traits\HandlesProxmoxErrors;
use Closure;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Deletes a VM that a migration left on a node its server isn't on. Nothing else in the panel
 * deletes a VM anywhere but at its server's own node and VMID.
 *
 * Such a VM has the UUID of its server, but so has one that an administrator imported as a server
 * of its own. The other server's row says so ({@see GuestIdentityService::identify()}), and an
 * import and a deletion of the same VM wait for each other here, so that the row is there before
 * the deletion looks for it.
 */
class LeftoverGuestService
{
    use HandlesProxmoxErrors;

    /** Longer than a look at the VM, a stop and the request to delete it take on a slow node. */
    private const LOCK_SECONDS = 300;

    private const WAIT_SECONDS = 15;

    /** How long a deletion that nobody saw end counts as one that runs. */
    private const TASK_SECONDS = 3600;

    public function __construct(
        private ProxmoxMigrationClient $client,
        private ProxmoxTaskWatcher $tasks,
        private GuestIdentityService $identity,
        private VmidAllocator $vmids,
    ) {}

    /**
     * Deletes the server's VM there. Can be repeated, and has to be until it says that there is none.
     *
     * @param  bool  $stops  Whether to stop one that runs. Proxmox doesn't delete it otherwise.
     * @return bool false while the VM is being deleted or imported
     *
     * @throws UnrecognizedLeftoverException when nothing says whose the VM there is
     * @throws ConnectionException
     * @throws RequestException
     */
    public function remove(Server $server, Node $node, int $vmid, bool $stops): bool
    {
        $lock = $this->lock($node, $vmid);

        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->delete($server, $node, $vmid, $stops);
        } catch (RequestException $e) {
            // Somebody else was at it at the same time.
            if ($this->isNonexistentVMError($e)) {
                return true;
            }

            throw $e;
        } finally {
            $lock->release();
        }
    }

    /**
     * Runs an import ({@see ImportGuestAction}) while nothing here can delete the VM it is about.
     *
     * @template T
     *
     * @param  Closure(): T  $import
     * @return T
     *
     * @throws GuestImportRefusedException when the VM is being deleted
     */
    public function keepDuring(Node $node, int $vmid, Closure $import): mixed
    {
        try {
            return $this->lock($node, $vmid)->block(self::WAIT_SECONDS, function () use ($node, $vmid, $import) {
                $upid = Cache::get($this->key($node, $vmid));

                if ($upid !== null && $this->tasks->finished($node, $upid) === null) {
                    throw new GuestImportRefusedException(ImportBlockReason::Locked);
                }

                return $import();
            });
        } catch (LockTimeoutException) {
            throw new GuestImportRefusedException(ImportBlockReason::Locked);
        }
    }

    /**
     * @throws UnrecognizedLeftoverException
     * @throws ConnectionException
     * @throws RequestException
     */
    private function delete(Server $server, Node $node, int $vmid, bool $stops): bool
    {
        $owner = $this->identity->identify($server, $node, $vmid);

        if ($owner === VmidOwner::UNKNOWN) {
            throw new UnrecognizedLeftoverException($node, $vmid);
        }

        if ($owner !== VmidOwner::THIS_SERVER) {
            return true;
        }

        $key = $this->key($node, $vmid);
        $upid = Cache::get($key);

        if ($upid === null) {
            $client = $this->client->unchecked(UncheckedGuest::MIGRATION_COPY);

            if ($stops && $this->isRunning($node, $vmid)) {
                $reason = $this->failureOf($this->await($node, $client->stopGuest($node, $vmid)));

                if ($reason !== null) {
                    throw new RuntimeException("Proxmox couldn't stop VMID {$vmid} on {$node->name}, which a migration left there: {$reason}");
                }

                if ($this->isRunning($node, $vmid)) {
                    return false;
                }
            }

            $upid = $client->destroyGuest($node, $vmid);
            // Large disks can take longer than this waits, and a second request would fail.
            Cache::put($key, $upid, self::TASK_SECONDS);
        }

        $task = $this->await($node, $upid);

        if ($task !== null) {
            Cache::forget($key);
        }

        if ($this->identity->identify($server, $node, $vmid) === VmidOwner::NO_GUEST) {
            return true;
        }

        if (($reason = $this->failureOf($task)) !== null) {
            throw new RuntimeException("Proxmox couldn't delete VMID {$vmid} on {$node->name}, which a migration left there: {$reason}");
        }

        return false;
    }

    /**
     * @phpstan-impure
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    private function isRunning(Node $node, int $vmid): bool
    {
        return ($this->client->getGuestStatus($node, $vmid)['status'] ?? null) === PowerState::RUNNING->value;
    }

    private function await(Node $node, ?string $upid): ?TaskData
    {
        return $upid === null ? null : $this->tasks->await($node, $upid, seconds: 10);
    }

    private function failureOf(?TaskData $task): ?string
    {
        return $task === null ? null : $this->tasks->failureReason($task);
    }

    private function lock(Node $node, int $vmid): Lock
    {
        return Cache::lock($this->key($node, $vmid).':lock', self::LOCK_SECONDS);
    }

    /** In a cluster a VMID is the same VM on every node. Holds the task that deletes it. */
    private function key(Node $node, int $vmid): string
    {
        [$scope, $id] = $this->vmids->scopeOf($node);

        return "leftover-guest:{$scope->value}:{$id}:{$vmid}";
    }
}
