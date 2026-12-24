<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Server\RestartSourceGuestJob;
use App\Models\Deployment;
use App\Models\ServerMigrationTransfer;
use App\Services\Proxmox\Server\ProxmoxMigrationClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;

/**
 * Keeps a guest that is being moved to another node from starting by itself.
 *
 * With `onboot` set, a source node that restarts between the copy and the
 * delete starts the old guest again: two servers then have one address, and
 * whatever the old one writes is lost with it. So `onboot` is off from before
 * the export until the copy has taken over, or the migration has been undone.
 *
 * A guest that gets another bridge or other addresses has it off for longer,
 * until they are written ({@see PendingNetworkService}). Its new node could
 * restart before that, and start it with the network of the old one. That goes
 * for `qm migrate` too.
 */
class MigrationOnbootService
{
    public function __construct(private ProxmoxMigrationClient $client) {}

    /**
     * Before the export or `qm migrate`, so the source can't start again
     * unnoticed. The copy then has it off as well.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function hold(Deployment $deployment): void
    {
        $server = $deployment->server;
        $config = $this->client->setServer($server)->getGuestConfig($server->node, $server->vmid);
        $isHeld = $this->isHeld($deployment);

        if ((int) ($config['onboot'] ?? 0) !== 1) {
            // Off because an earlier migration of this server switched it off
            // and hasn't been able to switch it on again yet.
            $earlier = $isHeld ? collect() : $this->earlierMoves($deployment);

            if ($earlier->isNotEmpty()) {
                $this->setHeld($deployment, true);
                $earlier->each(fn (Deployment $move) => $this->setHeld($move, false));
            }

            return;
        }

        // Before the write: one that times out may still have arrived.
        if (! $isHeld) {
            $this->setHeld($deployment, true);
        }

        $this->client->updateGuestConfig($server->node, $server->vmid, ['onboot' => 0]);
    }

    public function isHeld(Deployment $deployment): bool
    {
        $transfer = $this->transferOf($deployment);

        return $transfer !== null ? $transfer->holds_onboot : (bool) ($deployment->context['holds_onboot'] ?? false);
    }

    /**
     * Once the copy is checked. One whose network still has to be written gets
     * it after that.
     *
     * @throws RequestException
     * @throws ConnectionException
     */
    public function giveToCopy(ServerMigrationTransfer $transfer): void
    {
        $getsNetwork = PendingNetworkService::isChangedBy($transfer->server, $transfer->destinationInterface, $transfer->disposition);

        if ($transfer->holds_onboot && ! $getsNetwork) {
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
    public function giveBack(Deployment $deployment): void
    {
        if (! $this->isHeld($deployment)) {
            return;
        }

        $server = $deployment->server;

        $this->client->setServer($server)->updateGuestConfig($server->node, $server->vmid, ['onboot' => 1]);
        $this->setHeld($deployment, false);
    }

    public function setHeld(Deployment $deployment, bool $isHeld): void
    {
        $transfer = $this->transferOf($deployment);

        $transfer !== null
            ? $transfer->forceFill(['holds_onboot' => $isHeld])->save()
            : $deployment->refresh()->forceFill(['context->holds_onboot' => $isHeld])->save();
    }

    /** @return Collection<int, Deployment> */
    private function earlierMoves(Deployment $deployment): Collection
    {
        return Deployment::query()
            ->where('server_id', $deployment->server_id)
            ->whereKeyNot($deployment->id)
            ->where('type', DeploymentType::MIGRATE)
            ->where('status', DeploymentStatus::FAILED)
            ->where(fn (Builder $moves) => $moves
                ->where('context->holds_onboot', true)
                ->orWhereIn('id', ServerMigrationTransfer::query()
                    ->whereNotNull('rolled_back_at')
                    ->where('holds_onboot', true)
                    ->select('deployment_id')))
            ->get();
    }

    private function transferOf(Deployment $deployment): ?ServerMigrationTransfer
    {
        return ServerMigrationTransfer::firstWhere('deployment_id', $deployment->id);
    }
}
