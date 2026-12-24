<?php

namespace App\Support\Backups;

use App\Models\Backup;
use App\Models\Server;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * When a server's recent backups were started, those deleted since included. Without them,
 * deleting a backup would make room for the next one at once.
 */
final class BackupThrottle
{
    /** @return Collection<int, CarbonImmutable> oldest first */
    public static function startsOf(Server $server, int $seconds): Collection
    {
        $since = CarbonImmutable::now()->subSeconds($seconds);

        return $server->backups()
            ->createdWithinSeconds($seconds)
            ->pluck('created_at')
            ->map(fn ($at) => CarbonImmutable::parse($at))
            ->concat(self::deleted($server->id)->filter(fn (CarbonImmutable $at) => $at->greaterThanOrEqualTo($since)))
            ->sort()
            ->values();
    }

    /** Keeps the start of a backup that is being deleted, for as long as it counts. */
    public static function remember(Backup $backup): void
    {
        $period = (int) config('backups.throttles.period');
        $startedAt = CarbonImmutable::parse($backup->created_at);

        if ($period <= 0 || $startedAt->lessThan(now()->subSeconds($period))) {
            return;
        }

        Cache::put(
            self::key($backup->server_id),
            self::deleted($backup->server_id)
                ->filter(fn (CarbonImmutable $at) => $at->greaterThanOrEqualTo(now()->subSeconds($period)))
                ->push($startedAt)
                ->map(fn (CarbonImmutable $at) => $at->getTimestamp())
                ->values()
                ->all(),
            $period,
        );
    }

    /** @return Collection<int, CarbonImmutable> */
    private static function deleted(int $serverId): Collection
    {
        return collect(Cache::get(self::key($serverId), []))
            ->map(fn (int $at) => CarbonImmutable::createFromTimestamp($at));
    }

    private static function key(int $serverId): string
    {
        return "backups:deleted:{$serverId}";
    }
}
