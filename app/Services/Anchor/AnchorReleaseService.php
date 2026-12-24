<?php

namespace App\Services\Anchor;

use App\Data\Node\Updates\AgentUpdateData;
use App\Exceptions\Http\Admin\UpdateCheckFailedException;
use App\Services\Admin\ReleaseFeed;
use App\Support\Anchor\AnchorProtocol;
use Illuminate\Support\Facades\Cache;

/**
 * Which nodes run an Anchor older than the newest release.
 *
 * `updates:check` reads the releases once an hour and everything else reads
 * what it cached, as for the panel's own releases.
 *
 * @phpstan-import-type Release from ReleaseFeed
 */
class AnchorReleaseService
{
    public const CACHE_KEY = 'anchor:update-check';

    /** As long as the panel's own check is kept. */
    private const CACHE_DAYS = 7;

    public function __construct(private ReleaseFeed $feed) {}

    /**
     * Reads the releases and caches the newest one and the newest stable one,
     * which are all a node can be told about.
     *
     * @throws UpdateCheckFailedException when they cannot be fetched
     */
    public function check(): void
    {
        $repository = (string) config('convoy.updates.anchor_repository');
        $releases = collect($this->feed->fetch($repository));

        if ($releases->isEmpty()) {
            ReleaseFeed::failEmpty($repository);
        }

        Cache::put(
            self::CACHE_KEY,
            $releases->unique('prerelease')->values()->all(),
            now()->addDays(self::CACHE_DAYS),
        );
    }

    /**
     * The update for a node running `$version`, or null when it has the newest
     * one, reports no version, or runs a build that isn't a release.
     */
    public function updateFor(?string $version): ?AgentUpdateData
    {
        if ($version === null || ! ReleaseFeed::isVersion($version)) {
            return null;
        }

        $isInsecure = ReleaseFeed::isOlder($version, AnchorProtocol::PANEL_IDENTITY_ANCHOR_VERSION);
        $latest = ReleaseFeed::newestFor($version, $this->releases());

        if ($latest !== null && ReleaseFeed::isOlder($version, $latest['version'])) {
            return new AgentUpdateData($latest['version'], $latest['url'], $latest['releasedAt'], $isInsecure);
        }

        // The panel knows this one is needed without reading the releases.
        return $isInsecure
            ? new AgentUpdateData(AnchorProtocol::PANEL_IDENTITY_ANCHOR_VERSION, null, null, true)
            : null;
    }

    /** @return list<Release> newest version first */
    private function releases(): array
    {
        // Memoized: a page of nodes asks once per row.
        return Cache::memo()->get(self::CACHE_KEY) ?? [];
    }
}
