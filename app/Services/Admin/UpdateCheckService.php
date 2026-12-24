<?php

namespace App\Services\Admin;

use App\Console\Commands\Maintenance\CheckForUpdatesCommand;
use App\Data\Admin\UpdateStatusData;
use App\Enums\UpdateStatus;
use App\Exceptions\Http\Admin\UpdateCheckFailedException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/**
 * Tells the panel whether a newer release of itself exists.
 *
 * The check runs in the background ({@see CheckForUpdatesCommand})
 * and the result is cached; requests only ever read that cache. Same rule as
 * node status and Anchor liveness — an admin screen must never block on a third
 * party being reachable, and GitHub being slow should not slow the panel down.
 *
 * {@see ReleaseFeed} says which release a panel would take.
 */
class UpdateCheckService
{
    /**
     * The last successful check. Holds the release, not the comparison — the
     * running version is read fresh every time, so an upgrade reports correctly
     * without waiting for the next check to overwrite this.
     */
    public const CACHE_KEY = 'panel:update-check';

    /**
     * Far longer than the hourly schedule, so a check has to fail for days
     * before the panel forgets what it knew. It expires at all only so a panel
     * whose scheduler has stopped eventually stops claiming to be current.
     */
    private const CACHE_DAYS = 7;

    /**
     * What a source checkout reports, since the release workflow is what
     * rewrites `config/app.php` with the tag. There is no sensible comparison
     * between a git tree and a release, so these panels report UNKNOWN.
     */
    private const DEVELOPMENT_VERSION = 'canary';

    public function __construct(private readonly ReleaseFeed $feed) {}

    /**
     * The cached view of the latest release. Never performs a request, so it is
     * safe on any code path a browser can reach.
     */
    public function status(): UpdateStatusData
    {
        return $this->toStatus(Cache::get(self::CACHE_KEY));
    }

    /**
     * Fetches the newest release this panel would take and caches it.
     *
     * A failed fetch leaves the previous result in place rather than blanking
     * it: a transient GitHub outage should not make an out-of-date panel look
     * up to date.
     *
     * @throws UpdateCheckFailedException when the release cannot be fetched or parsed
     */
    public function check(): UpdateStatusData
    {
        $release = $this->fetchLatestRelease();

        Cache::put(self::CACHE_KEY, $release, now()->addDays(self::CACHE_DAYS));

        return $this->toStatus($release);
    }

    /**
     * @return array{version: string, url: string|null, releasedAt: string|null, checkedAt: string}
     *
     * @throws UpdateCheckFailedException
     */
    private function fetchLatestRelease(): array
    {
        $repository = (string) config('convoy.updates.repository');
        $release = ReleaseFeed::newestFor((string) config('app.version'), $this->feed->fetch($repository))
            ?? ReleaseFeed::failEmpty($repository);

        return [
            'version' => $release['version'],
            'url' => $release['url'],
            'releasedAt' => $release['releasedAt'],
            'checkedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array{version: string, url: string|null, releasedAt: string|null, checkedAt: string}|null  $release
     */
    private function toStatus(?array $release): UpdateStatusData
    {
        $current = (string) config('app.version');
        $checkedAt = $release === null ? null : Arr::get($release, 'checkedAt');
        $latest = $release === null ? null : Arr::get($release, 'version');

        $comparable = $latest !== null && $current !== self::DEVELOPMENT_VERSION;

        // Running something newer than any release found: that release isn't the latest.
        if ($comparable && version_compare($latest, ReleaseFeed::normalize($current), '<')) {
            $release = $latest = null;
        }

        $updateAvailable = $comparable
            && $latest !== null
            && version_compare($latest, ReleaseFeed::normalize($current), '>');

        return new UpdateStatusData(
            currentVersion: $current,
            latestVersion: $latest,
            releaseUrl: $release === null ? null : Arr::get($release, 'url'),
            releasedAt: $release === null ? null : Arr::get($release, 'releasedAt'),
            checkedAt: $checkedAt,
            repository: (string) config('convoy.updates.repository'),
            updateAvailable: $updateAvailable,
            status: match (true) {
                ! $comparable => UpdateStatus::UNKNOWN,
                $updateAvailable => UpdateStatus::UPDATE_AVAILABLE,
                default => UpdateStatus::UP_TO_DATE,
            },
        );
    }
}
