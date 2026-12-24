<?php

namespace App\Console\Commands\Server;

use App\Jobs\Server\SyncServerRateLimitJob;
use App\Models\Server;
use App\Services\Servers\ServerBandwidthNotifier;
use App\Support\Jobs\JobQueue;
use Illuminate\Console\Command;
use Illuminate\Contracts\Database\Query\Builder;

class ResetUsagesCommand extends Command
{
    /**
     * @var string
     */
    protected $description = 'Reset each server\'s bandwidth usage on its own monthly anniversary.';

    /**
     * @var string
     */
    protected $signature = 'servers:reset-usages';

    /**
     * Runs daily and zeroes the bandwidth usage of every server whose reset
     * anchor falls on today. The anchor is `bandwidth_reset_day`, falling back to
     * the server's creation day. Anchors past the current month's length (e.g. 31
     * in February) collapse onto the last day of the month.
     *
     * See docs/bandwidth-rate-limiting-plan.md §6.
     */
    public function handle(): void
    {
        $now = now();
        $today = $now->day;
        $daysInMonth = $now->daysInMonth;

        // COALESCE(bandwidth_reset_day, day-of-created_at): the effective anchor.
        $anchor = 'COALESCE(bandwidth_reset_day, EXTRACT(DAY FROM created_at))';

        $due = Server::query()
            ->where(function (Builder $query) use ($anchor, $today, $daysInMonth) {
                $query->whereRaw("{$anchor} = ?", [$today]);

                // On the last day of the month, also sweep anchors that never
                // occur this month (29–31 in short months).
                if ($today === $daysInMonth) {
                    $query->orWhereRaw("{$anchor} > ?", [$daysInMonth]);
                }
            });

        // Back to full speed now rather than at the next scheduled sync.
        $slowed = (clone $due)->where('bandwidth_level', ServerBandwidthNotifier::REACHED)->get();

        $count = $due->update([
            'bandwidth_usage' => 0,
            'bandwidth_level' => 0,
            'bandwidth_emailed_level' => 0,
        ]);

        $slowed->filter(fn (Server $server) => $server->hasGuest())
            ->each(fn (Server $server) => SyncServerRateLimitJob::dispatch($server)->onQueue(JobQueue::SYNC));

        $this->info("Reset bandwidth usage for {$count} server(s).");
    }
}
