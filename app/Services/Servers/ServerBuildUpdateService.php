<?php

namespace App\Services\Servers;

use App\Enums\Server\ServerLifecycle;
use App\Exceptions\Http\Server\ConfigModifiedException;
use App\Exceptions\Proxmox\RequestException;
use App\Exceptions\Service\Server\Allocation\DiskResizeFailedException;
use App\Exceptions\Service\Server\Allocation\DiskUpdateFailedException;
use App\Exceptions\Service\Server\ServerBuildNotSavedException;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Server;
use App\Traits\HandlesProxmoxErrors;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;

use function array_intersect;
use function in_array;

/**
 * Changes what a server may use, on the server's row and on its guest together: when Proxmox
 * refuses the guest's part, nothing is saved.
 */
class ServerBuildUpdateService
{
    use HandlesProxmoxErrors;

    /** The settings that are also in the guest's config. The rest only the panel reads. */
    private const GUEST_ATTRIBUTES = ['cpu', 'memory', 'disk', 'network_interface_id', 'vlan_tag'];

    /** What the speed of the guest's network card follows from. */
    private const RATE_ATTRIBUTES = [
        'speed_limit', 'bandwidth_limit', 'bandwidth_reset_day', 'overage_penalty', 'network_interface_id', 'vlan_tag',
    ];

    public function __construct(
        private ConnectionInterface $connection,
        private ServerNetworkService $networkService,
        private VmSyncService $vmSync,
        private ServerBandwidthNotifier $bandwidth,
        private PendingRestartService $pendingRestart,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  ?list<int>  $addressIds  the addresses the server should hold, or null to keep its own
     * @return list<string> the attributes that changed
     *
     * @throws ServerBuildNotSavedException
     */
    public function handle(Server $server, array $attributes, ?array $addressIds = null): array
    {
        try {
            $changed = $this->connection->transaction(function () use ($server, $attributes, $addressIds) {
                $server->update($attributes);

                // Read now: the sync below can save the server again (it stamps a missing
                // smbios_uuid), and getChanges() only remembers the last save.
                $changed = $server->getChangedAttributeNames();

                // The primary disk row mirrors the column; the disks list reads the row.
                if (in_array('disk', $changed, true)) {
                    $server->primaryDisk()->update(['size' => $server->disk]);
                }

                if ($addressIds !== null) {
                    $this->networkService->syncAddresses($server, $addressIds);
                }

                $isGuestAffected = $addressIds !== null || array_intersect($changed, self::GUEST_ATTRIBUTES) !== [];

                // A quota or a reset day has nothing to do with the node, and
                // going through its whole config takes seconds.
                if ($isGuestAffected) {
                    $this->syncGuest($server);
                }

                return $changed;
            });

            // Otherwise a new speed limit or quota only counts from the next scheduled sync.
            if ($server->hasGuest() && array_intersect($changed, self::RATE_ATTRIBUTES) !== []) {
                SyncServerRateLimitJob::dispatch($server)->afterCommit();
            }

            if (array_intersect($changed, ['bandwidth_limit', 'bandwidth_usage']) !== []) {
                $this->bandwidth->check($server);
            }

            return $changed;
        } catch (RequestException|ConnectionException|ConfigModifiedException|DiskResizeFailedException|DiskUpdateFailedException $e) {
            $server->refresh();

            // Proxmox may have taken part of it, the vCPUs before a refused disk for one.
            if (! $e instanceof ConnectionException) {
                rescue(fn () => $this->vmSync->handle($server), report: false);
            }

            throw new ServerBuildNotSavedException($e);
        }
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    private function syncGuest(Server $server): void
    {
        // The next build makes the guest from these settings.
        if (! $server->hasGuest() && $server->lifecycle !== ServerLifecycle::INSTALLING) {
            return;
        }

        try {
            $this->vmSync->handle($server);
            $this->pendingRestart->hardwareChanged($server);
        } catch (RequestException $e) {
            // An install that hasn't made its guest yet reads the settings when it does.
            if ($server->lifecycle === ServerLifecycle::INSTALLING && $this->isNonexistentVMError($e)) {
                return;
            }

            throw $e;
        }
    }
}
