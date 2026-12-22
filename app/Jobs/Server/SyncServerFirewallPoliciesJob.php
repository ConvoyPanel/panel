<?php

namespace App\Jobs\Server;

use App\Models\Server;
use App\Services\Servers\FirewallPolicyService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Gives one server the `GROUP` rows of the firewall policies that apply to it.
 *
 * Unique until it starts, so a burst of changes queues one sync per server,
 * and a change made while it runs queues another.
 */
class SyncServerFirewallPoliciesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(protected int $serverId) {}

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(FirewallPolicyService $service): void
    {
        $server = Server::query()->with('node')->find($this->serverId);

        if ($server !== null) {
            $service->syncServer($server);
        }
    }
}
