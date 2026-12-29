<?php

namespace App\Console\Commands\Server;

use App\Enums\Node\NodeStatus;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Servers\GuestIdentityService;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;

/**
 * Records the VM UUID of servers from before it was kept, so that by the time one is deleted or
 * rebuilt Convoy can tell its VM from another one at the same VMID.
 */
class RecordGuestIdentitiesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Record the VM UUID of servers that have none yet.';

    /**
     * @var string
     */
    protected $signature = 'servers:record-identities';

    public function handle(GuestIdentityService $identity): int
    {
        Node::query()
            ->where('status', NodeStatus::ONLINE)
            ->each(function (Node $node) use ($identity) {
                $servers = $node->servers()->whereNull('smbios_uuid')->get()
                    ->filter(fn (Server $server): bool => $server->hasGuest() && ! $server->lifecycle->isBusy());

                foreach ($servers as $server) {
                    try {
                        $identity->remember($server->setRelation('node', $node));
                    } catch (RequestException) {
                        continue;
                    } catch (ConnectionException) {
                        // The rest of the node's servers would wait out the same timeout.
                        break;
                    }
                }
            });

        return self::SUCCESS;
    }
}
