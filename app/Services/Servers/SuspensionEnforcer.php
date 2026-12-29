<?php

namespace App\Services\Servers;

use App\Data\Cluster\ServerResourceData;
use App\Enums\Server\PowerCommand;
use App\Enums\Server\PowerState;
use App\Models\Node;
use App\Models\Server;
use App\Services\Nodes\NodeChangePause;
use App\Services\Proxmox\Server\ProxmoxPowerClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps suspended servers stopped.
 *
 * Suspending a server stops it once, and that stop can miss: Proxmox refuses it while a backup
 * has the guest locked, an install or a restore that was already under way can start the guest
 * afterward, and so can someone in Proxmox. Every node poll says which guests are running, so
 * a suspended one is stopped again here.
 */
class SuspensionEnforcer
{
    public function __construct(
        private ProxmoxPowerClient $power,
        private GuestIdentityService $identity,
        private NodeChangePause $pause,
    ) {}

    /**
     * @param  Collection<int, ServerResourceData>  $guests  the guests the node's poll reported
     */
    public function handle(Node $node, Collection $guests): void
    {
        if ($this->pause->isActive()) {
            return;
        }

        $running = $guests
            // A locked guest refuses the stop. The next poll sees it unlocked.
            ->filter(fn (ServerResourceData $guest): bool => $guest->nodeName === $node->name
                && $guest->status === PowerState::RUNNING->value
                && $guest->lockStatus === null)
            ->pluck('vmid')
            ->all();

        if ($running === []) {
            return;
        }

        $node->servers()
            ->whereNotNull('suspended_at')
            ->whereIn('vmid', $running)
            ->get()
            // The guest under this VMID may not be this server.
            ->reject(fn (Server $server): bool => $server->placementInDoubt())
            ->each(function (Server $server) {
                try {
                    $this->identity->assertNotReplaced($server);

                    $this->power->setServer($server)->send(PowerCommand::KILL);

                    Log::info('Stopped a suspended server that was running.', ['server_id' => $server->id]);
                } catch (Throwable $e) {
                    Log::warning('Could not stop a suspended server that is running.', [
                        'server_id' => $server->id,
                        'message' => $e->getMessage(),
                    ]);
                }
            });
    }
}
