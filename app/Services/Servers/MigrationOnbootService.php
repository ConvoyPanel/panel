<?php

namespace App\Services\Servers;

use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use Illuminate\Http\Client\ConnectionException;

/**
 * Keeps a guest that is being copied to another node from starting by itself.
 *
 * With `onboot` set, a source node that restarts between the copy and the
 * delete starts the old guest again: two servers then have one address, and
 * whatever the old one writes is lost with it. So `onboot` is off from before
 * the export until the copy has taken over, or the migration has been undone.
 */
class MigrationOnbootService
{
    public function __construct(private ProxmoxMigrationClient $client) {}

    /**
     * Before the export, so the source can't start again unnoticed. The archive
     * then has it off as well, which {@see giveToCopy()} puts right.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function hold(ServerMigrationTransfer $transfer): void
    {
        if ($transfer->holds_onboot) {
            return;
        }

        $config = $this->client->setServer($transfer->server)->getGuestConfig($transfer->sourceNode, $transfer->source_vmid);

        if ((int) ($config['onboot'] ?? 0) !== 1) {
            // Off because an earlier migration of this server switched it off
            // and hasn't been able to switch it on again yet.
            $earlier = ServerMigrationTransfer::query()
                ->where('server_id', $transfer->server_id)
                ->whereKeyNot($transfer->id)
                ->whereNotNull('rolled_back_at')
                ->where('holds_onboot', true);

            if ((clone $earlier)->exists()) {
                $transfer->forceFill(['holds_onboot' => true])->save();
                $earlier->update(['holds_onboot' => false]);
            }

            return;
        }

        // Before the write: one that times out may still have arrived.
        $transfer->forceFill(['holds_onboot' => true])->save();
        $this->client->updateGuestConfig($transfer->sourceNode, $transfer->source_vmid, ['onboot' => 0]);
    }

    /**
     * @throws RequestException
     * @throws ConnectionException
     */
    public function giveToCopy(ServerMigrationTransfer $transfer): void
    {
        if ($transfer->holds_onboot) {
            $this->client->unchecked(UncheckedGuest::MIGRATION_COPY)
                ->updateGuestConfig($transfer->destinationNode, $transfer->destination_vmid, ['onboot' => 1]);
        }
    }

    /**
     * After a rollback; see {@see RestartSourceGuestJob}, which keeps trying.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function giveBack(ServerMigrationTransfer $transfer): void
    {
        if ($transfer->holds_onboot) {
            $this->client->setServer($transfer->server)->updateGuestConfig($transfer->sourceNode, $transfer->source_vmid, ['onboot' => 1]);
            $transfer->forceFill(['holds_onboot' => false])->save();
        }
    }
}
