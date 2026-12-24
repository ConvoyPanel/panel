<?php

namespace App\Jobs\Node;

use App\Models\Cluster;
use App\Services\Nodes\ClusterFirewallService;
use App\Support\FailureReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Turns on the datacenter firewall of a scope an admin approved it for. It
 * writes every member's host options and every server's policies first, which
 * is too many Proxmox calls for a request.
 *
 * One try: a failure leaves the firewall off and says why on the node page, and
 * the admin decides whether to try again.
 */
class EnableClusterFirewallJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Inside the queue's retry_after (330 s) with the overlap lock's margin, so a
    // slow run is never handed to a second worker.
    public int $timeout = 290;

    public function __construct(protected int $clusterId) {}

    public function handle(ClusterFirewallService $service): void
    {
        $cluster = Cluster::find($this->clusterId);

        if ($cluster !== null) {
            $service->enable($cluster);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Cluster::query()->whereKey($this->clusterId)->update([
            'firewall_enabling_at' => null,
            'firewall_error' => mb_substr(($exception === null ? null : FailureReason::ofCall($exception)) ?? 'The firewall could not be turned on.', 0, 255),
        ]);
    }
}
