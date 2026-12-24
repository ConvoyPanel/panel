<?php

namespace App\Jobs\Server;

use App\Exceptions\Proxmox\RequestException;
use App\Jobs\Middleware\LeaveReplacedGuest;
use App\Jobs\Middleware\SkipIfNodeIsDown;
use App\Jobs\Middleware\SkipWhileNodeChangesPaused;
use App\Models\Server;
use App\Services\Servers\FirewallPolicyReconciler;
use App\Services\Servers\FirewallPolicyService;
use App\Support\FailureReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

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

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SkipWhileNodeChangesPaused, new LeaveReplacedGuest];
    }

    public function handle(FirewallPolicyService $service, FirewallPolicyReconciler $reconciler): void
    {
        $server = Server::query()->with('node')->find($this->serverId);

        // A server without a guest gets its policies when it's built.
        if ($server === null || ! $server->hasGuest()) {
            return;
        }

        // Trying would only wait for the timeout. The node is brought up to date
        // when it's back.
        if (SkipIfNodeIsDown::isDown($server->node)) {
            $reconciler->serverFailed($server, error: null);

            return;
        }

        $service->syncServer($server);
    }

    public function failed(?Throwable $exception): void
    {
        $server = Server::query()->with('node')->find($this->serverId);

        if ($server !== null) {
            app(FirewallPolicyReconciler::class)->serverFailed(
                $server,
                $exception instanceof RequestException ? "{$server->name}: ".FailureReason::ofCall($exception) : null,
            );
        }
    }
}
