<?php

namespace App\Console\Commands\Server;

use App\Models\Server;
use App\Services\Servers\BandwidthPeriodService;
use Illuminate\Console\Command;

class ResetUsagesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Start each server\'s bandwidth usage over on its reset day, and keep what it used.';

    /**
     * @var string
     */
    protected $signature = 'servers:reset-usages';

    /**
     * Runs daily. It looks at when each server's period should have ended rather than at today's
     * date, so a day the panel was down is made up for on the next one.
     */
    public function handle(BandwidthPeriodService $periods): void
    {
        $count = 0;

        Server::query()
            ->select(['id', 'created_at', 'bandwidth_reset_day', 'bandwidth_period_started_at'])
            ->lazyById()
            ->filter(fn (Server $server) => $server->bandwidthPeriodEnd()->isPast())
            ->each(function (Server $server) use ($periods, &$count): void {
                $periods->close($server->id);
                $count++;
            });

        $this->info("Reset bandwidth usage for {$count} server(s).");
    }
}
