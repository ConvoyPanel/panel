<?php

namespace App\Services\Servers;

use App\Enums\Server\DeploymentStatus;
use App\Enums\Server\DeploymentType;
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
 * the export until the migration has been undone, or the server is on its new
 * node and has its network there ({@see PendingNetworkService}). A copy that
 * has it earlier would start beside the server when the migration is undone and
 * its node restarts.
 *
 * `qm migrate` makes no copy, so only a guest that gets another bridge or other
 * addresses has it off then.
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
