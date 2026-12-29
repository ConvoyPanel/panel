<?php

namespace App\Services\Servers;

use App\Data\Server\Bandwidth\BandwidthUsageData;
use App\Enums\Webhook\WebhookEvent;
use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Server;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Jobs\JobQueue;
use Illuminate\Database\ConnectionInterface;

/**
 * Ends a server's bandwidth period: what it used is kept and sent, and its usage starts over.
 */
class BandwidthPeriodService
{
    public function __construct(
        private ConnectionInterface $connection,
        private WebhookDispatcher $webhooks,
    ) {}

    public function close(int $serverId): void
    {
        $this->connection->transaction(function () use ($serverId): void {
            // Locked, or traffic the sync counts between the read and the write is in neither.
            $server = Server::query()->lockForUpdate()->find($serverId);

            if ($server === null || ! $server->bandwidthPeriodEnd()->isPast()) {
                return;
            }

            $period = $server->bandwidthPeriods()->create([
                'started_at' => $server->bandwidthPeriodStart(),
                'ended_at' => $endedAt = now()->startOfSecond(),
                'usage' => $server->bandwidth_usage,
                'limit' => $server->bandwidth_limit,
            ]);

            $wasReached = $server->bandwidth_level === ServerBandwidthNotifier::REACHED;

            $server->update([
                'bandwidth_usage' => 0,
                'bandwidth_level' => 0,
                'bandwidth_emailed_level' => 0,
                'bandwidth_period_started_at' => $endedAt,
            ]);

            // Back to full speed now rather than at the next scheduled sync.
            if ($wasReached && $server->hasGuest()) {
                SyncServerRateLimitJob::dispatch($server)->onQueue(JobQueue::SYNC)->afterCommit();
            }

            $this->webhooks->notify(WebhookEvent::BANDWIDTH_RESET, $server, [
                'bandwidth' => BandwidthUsageData::finished($period)->toArray(),
            ]);
        });
    }
}
