<?php

namespace App\Services\Nodes;

use App\Data\Server\Proxmox\Usages\ServerTimepointData;
use App\Enums\Server\ServerFlagReason;
use App\Enums\Server\StatisticTimeRange;
use App\Enums\Server\UncheckedGuest;
use App\Exceptions\Proxmox\RequestException;
use App\Models\Node;
use App\Models\Server;
use App\Services\Proxmox\Server\ProxmoxStatisticsClient;
use App\Services\Servers\ServerBandwidthNotifier;
use Carbon\Carbon;

class ServerUsagesSyncService
{
    public function __construct(
        private ProxmoxStatisticsClient $client,
        private ServerBandwidthNotifier $notifier,
    ) {}

    public function handle(Node $node): void
    {
        $servers = $node->servers;

        $servers->each(function (Server $server): void {
            // The traffic is another VM's.
            if ($server->flag_reason === ServerFlagReason::IDENTITY_MISMATCH) {
                return;
            }

            try {
                $timepoints = $this->client->setServer($server)->unchecked(UncheckedGuest::COMPARED_REGULARLY)->getStatistics(
                    StatisticTimeRange::HOUR_AGO,
                );

                $used = 0;
                // Nothing from before the server existed: a VMID can be reused, and the node keeps
                // the last guest's traffic under it.
                $countedUntil = $server->hydrated_at
                    ? Carbon::parse($server->hydrated_at)
                    : Carbon::now()->firstOfMonth()->max(Carbon::parse($server->created_at));
                $lastCounted = null;

                foreach ($timepoints as $timepoint) {
                    /* @var ServerTimepointData $timepoint */
                    if (! $timepoint->timestamp->gt($countedUntil)) {
                        continue;
                    }

                    // we multiply it by 60 seconds because each metric is
                    // recorded every 1 minute but the values like netin and
                    // netout are in bytes/sec
                    $traffic = $timepoint->network->in * 60 + $timepoint->network->out * 60;

                    if ($traffic > 0) {
                        $used += $traffic;
                        $lastCounted = $timepoint->timestamp->max($lastCounted ?? $timepoint->timestamp);
                    }
                }

                // Added in the database rather than written as a total read
                // before the statistics call: an admin's edit or the monthly
                // reset made in the meantime would be overwritten.
                //
                // `hydrated_at` is the time of the last minute counted, not of this sync. Proxmox
                // writes a minute's row a little after the minute ends, so a sync that recorded its
                // own time would step over the row before it existed and never count it.
                if ($lastCounted !== null) {
                    $server->increment('bandwidth_usage', $used, [
                        'hydrated_at' => $lastCounted->setTimezone(config('app.timezone')),
                    ]);

                    // The total in the database, which isn't what was read before the call.
                    $this->notifier->check($server->refresh());
                }
            } catch (RequestException $e) {
                // do nothing
            }
        });
    }
}
