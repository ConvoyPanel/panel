<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\ExpiringWithoutOverlapping;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxConfigClient;
use App\Services\Servers\GuestIdentityService;
use App\Services\Servers\ServerFirewallService;
use App\Services\Servers\ServerNetworkService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\WithoutRelations;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Brings an imported guest in line with the server Convoy recorded for it.
 *
 * A copy of another server's VM gets a UUID of its own first, so that the two can't be mistaken
 * for each other.
 *
 * Removes the NICs past `net0` (and their `ipconfigN`), then runs the usual
 * network sync: `ipconfig0` is rewritten from the addresses the server holds,
 * which drops any the admin chose to remove, and the firewall's IP filter
 * holds exactly those addresses. Cloud-init applies `ipconfig0` at the guest's
 * next boot.
 *
 * That sync turns the guest's firewall on, and without a policy Proxmox drops
 * everything inbound. So a guest that nothing filtered gets the policies of a
 * server Convoy created, and one that was filtered keeps its own.
 */
class FinishGuestImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * Long enough for a node that restarts. A copy that never got a UUID of its own can't be used.
     *
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public int $timeout = 60;

    /**
     * @param  array<int, string>  $removeInterfaces  `net1`, ...
     */
    public function __construct(
        #[WithoutRelations]
        public Server $server,
        public array $removeInterfaces = [],
    ) {}

    public function middleware(): array
    {
        return [new ExpiringWithoutOverlapping((string) $this->server->id, $this->timeout)];
    }

    /**
     * @throws RequestException
     */
    public function handle(
        ProxmoxConfigClient $config,
        ServerNetworkService $network,
        ServerFirewallService $firewall,
        GuestIdentityService $identity,
    ): void {
        $identity->separate($this->server);

        if ($this->removeInterfaces !== []) {
            $raw = $config->setServer($this->server)->getRawConfig();

            $keys = collect($this->removeInterfaces)
                ->flatMap(fn (string $nic): array => [$nic, 'ipconfig'.substr($nic, 3)])
                ->filter(fn (string $key): bool => array_key_exists($key, $raw))
                ->values();

            if ($keys->isNotEmpty()) {
                $config->setServer($this->server)->update(['delete' => $keys->join(',')]);
            }
        }

        if (! $firewall->isFiltering($this->server, $config->setServer($this->server)->getConfig())) {
            $firewall->seedDefaultPolicies($this->server);
        }

        $network->syncSettings($this->server);
    }
}
