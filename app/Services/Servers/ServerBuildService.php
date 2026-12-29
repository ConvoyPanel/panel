<?php

namespace App\Services\Servers;

use App\Data\Server\Proxmox\Activity\TaskData;
use App\Enums\Server\ProxmoxLock;
use App\Enums\Server\UncheckedGuest;
use App\Enums\Server\VmidOwner;
use App\Exceptions\Proxmox\RequestException;
use App\Models\ImageVersion;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Cluster\ProxmoxResourceClient;
use App\Services\Proxmox\Server\ProxmoxActivityClient;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Proxmox\Server\ProxmoxServerClient;
use App\Support\ByteUnit;
use App\Traits\HandlesProxmoxErrors;
use Illuminate\Http\Client\ConnectionException;

use function str_contains;
use function strtolower;

class ServerBuildService
{
    use HandlesProxmoxErrors;

    public function __construct(
        private ProxmoxServerClient $serverClient,
        private ProxmoxResourceClient $resourceClient,
        private ProxmoxActivityClient $activityClient,
        private ServerNetworkService $networkService,
        private ProxmoxConfigClient $configClient,
    ) {}

    /**
     * @return string Task UPID
     *
     * Deletes whatever guest has the VMID, so the caller checks whose it is
     * first (see GuestIdentityService). One that is already gone surfaces as a
     * RequestException the caller recognizes via HandlesProxmoxErrors and
     * treats as an already-complete delete.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function delete(Server $server): string
    {
        return $this->serverClient->setServer($server)->delete();
    }

    /**
     * @return string Job UPID
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function build(Server $server, ImageVersion $version, array $volids): string
    {
        // The system disk is imported into the image's boot slot. The primary
        // disk's row starts without a slot, and nothing else fills it in. Before
        // the create, which can start on the node and still time out here.
        $server->disks()->where('is_primary', true)
            ->update(['interface' => $version->definition->bootDiskSlot()]);

        return $this->serverClient->setServer($server)->create(
            $version,
            $volids,
            $this->networkService->initialNetworkDevice($server),
        );
    }

    /**
     * Whose guest has the server's VMID.
     *
     * Read from the guest's own config. The cluster's resource list carries a name too, but it
     * is a status update behind, so a guest created moments ago has none there and used to be
     * taken for somebody else's.
     */
    public function guestAtVmid(Server $server): VmidOwner
    {
        try {
            $config = $this->configClient->setServer($server)->unchecked(UncheckedGuest::COMPARED_BY_CALLER)->getRawConfig();
        } catch (RequestException $e) {
            // No such VM on this node: the VMID is a container's, or a guest's on another
            // member of the cluster.
            return $this->isNonexistentVMError($e) ? VmidOwner::ANOTHER_GUEST : VmidOwner::UNKNOWN;
        } catch (ConnectionException) {
            return VmidOwner::UNKNOWN;
        }

        // The rest of the config is only written once the disks are in place.
        if (($config['lock'] ?? null) === ProxmoxLock::CREATE->value) {
            return VmidOwner::THIS_SERVER;
        }

        $uuid = $server->smbios_uuid;

        if ($uuid !== null && str_contains(strtolower($config['smbios1'] ?? ''), "uuid={$uuid}")) {
            return VmidOwner::THIS_SERVER;
        }

        return ($config['name'] ?? null) === $server->hostname ? VmidOwner::UNKNOWN : VmidOwner::ANOTHER_GUEST;
    }

    /**
     * The task creating the server's guest, for a create whose answer the panel missed.
     *
     * @return string Its UPID, or empty when the node doesn't list one.
     */
    public function findCreateTask(Server $server): string
    {
        try {
            $task = $this->activityClient->setServer($server)->getTasks(limitRows: 50, source: 'all')
                ->filter(fn (TaskData $task): bool => $task->type === 'qmcreate' && $task->targetId === (string) $server->vmid)
                ->sortByDesc(fn (TaskData $task) => $task->startTime->getTimestamp())
                ->first();
        } catch (RequestException|ConnectionException) {
            return '';
        }

        return $task->uniqueProcessId ?? '';
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function isVmCreated(Server $server): bool
    {
        $servers = $this->resourceClient->setServer($server)->getResources();

        // The import holds a `create` lock rather than a `clone` one. Reading
        // the wrong lock would report the VM ready while Proxmox was still
        // writing its disk, and every step after this assumes a finished guest.
        $vm = $servers->where('vmid', $server->vmid)
            ->where('lockStatus', '!=', ProxmoxLock::CREATE)
            ->first();

        if ($vm) {
            return true;
        }

        return false;
    }

    /**
     * Byte progress of an import, read from the task log.
     *
     * Proxmox reports a disk import the way it reported a clone -- one
     * `transferred X of Y` line per drive, rewritten as it goes -- so the
     * aggregation is unchanged; only the line that opens a new drive differs.
     * Both openers are matched because a node mid-upgrade can emit either, and
     * an unrecognized log costs a progress bar rather than a build: completion
     * is decided by the guest's lock state, never by this.
     *
     * @param  string  $upid  The unique process ID for the task.
     * @return array [int, int] Current and total bytes.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function getImportProgress(Node $node, string $upid): array
    {
        // Get logs in chronological order to correctly track the context of each clone operation.
        $logs = $this->activityClient->setNode($node)->getLogsByTask(upid: $upid, limitLinesTo: 1000);

        $progressPerDisk = [];
        $currentDiskId = null;

        // Regex to identify the start of a new disk clone and capture its unique identifier.
        $diskIdRegex = '/(?:create full clone of drive|importing disk .* to) .*\((.*)\)/';
        // Regex to capture the current and total transferred data from a progress line.
        $progressRegex = '/transferred\s+([\d.]+)\s+([A-Za-z]+)\s+of\s+([\d.]+)\s+([A-Za-z]+)/';

        foreach ($logs as $log) {
            $line = $log->text;
            // Check if a new disk clone operation has started.
            if (preg_match($diskIdRegex, $line, $matches)) {
                $currentDiskId = $matches[1];
                // Initialize progress for this new disk if we haven't seen it before.
                if (! isset($progressPerDisk[$currentDiskId])) {
                    $progressPerDisk[$currentDiskId] = ['current' => 0, 'total' => 0];
                }
            }

            // If we are within the context of a specific disk clone, look for progress lines.
            if ($currentDiskId && preg_match($progressRegex, $line, $matches)) {
                $currentValue = (float) $matches[1];
                $currentUnit = $matches[2];
                $totalValue = (float) $matches[3];
                $totalUnit = $matches[4];

                // Update the latest progress for the current disk.
                // As we iterate, this will be overwritten until we have the final value for this disk.
                $progressPerDisk[$currentDiskId] = [
                    'current' => ByteUnit::fromIec($currentUnit)?->toBytes($currentValue) ?? 0,
                    'total' => ByteUnit::fromIec($totalUnit)?->toBytes($totalValue) ?? 0,
                ];
            }
        }

        $total = 0;
        $current = 0;

        // Sum up the final progress from all disk operations found in the logs.
        foreach ($progressPerDisk as $progress) {
            $total += $progress['total'];
            $current += $progress['current'];
        }

        return [$current, $total];
    }

    /**
     * Byte progress of an image download onto a node.
     *
     * Proxmox runs the download through wget, whose dot progress is the log:
     *
     *     Length: 10447618048 (9.7G)
     *          0K ........ ........ ........ ........  0% 33.1M 5m0s
     *     2293760K ........ ........ ........ ........ 22% 45.6M 3m57s
     *
     * The number leading a line is how much had arrived before it, and the
     * percentage how much by its end, so whichever is further along is the
     * reading. Neither depends on how many bytes a dot stands for. The fetch
     * step finishes when the file is actually on the node, so a log this cannot
     * parse costs the bar its movement and nothing else.
     *
     * @return array [int, int] Current and total bytes; [0, 0] when unreadable.
     *
     * @throws ConnectionException
     * @throws RequestException
     */
    public function getDownloadProgress(Node $node, string $upid): array
    {
        $logs = $this->activityClient->setNode($node)->getLogsByTask(upid: $upid, limitLinesTo: 1000);

        $current = 0;
        $total = 0;

        foreach ($logs as $log) {
            if (preg_match('/^Length:\s+(\d+)/', $log->text, $matches)) {
                $total = (int) $matches[1];
            } elseif (preg_match('/^\s*(\d+)K\s[.\s]+(?:(\d{1,3})%)?/', $log->text, $matches)) {
                $current = max(
                    $current,
                    (int) $matches[1] * 1024,
                    isset($matches[2]) ? intdiv($total * (int) $matches[2], 100) : 0,
                );
            }
        }

        return [$current, $total];
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function isVmDeleted(Server $server): bool
    {
        $servers = $this->resourceClient->setServer($server)->getResources();

        $vm = $servers->where('vmid', $server->vmid)->first();

        if ($vm) {
            return false;
        }

        return true;
    }
}
