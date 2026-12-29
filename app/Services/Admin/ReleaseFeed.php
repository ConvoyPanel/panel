<?php

namespace App\Services\Admin;

use App\Exceptions\Http\Admin\UpdateCheckFailedException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * A GitHub repository's published releases, and which of them an installation
 * would take.
 *
 * Only published releases count: the release workflow opens a draft, so a tag
 * alone never announces an update. Prereleases count only for an installation
 * that runs one, which is otherwise told the last stable release is the newest
 * there is. The highest version wins rather than GitHub's `/releases/latest`,
 * which can be a fix to an older major version published since.
 *
 * @phpstan-type Release array{version: string, url: string|null, releasedAt: string|null, prerelease: bool}
 */
class ReleaseFeed
{
    private const TIMEOUT_SECONDS = 10;

    /**
     * @return list<Release> newest version first
     *
     * @throws UpdateCheckFailedException when the list cannot be fetched
     */
    public function fetch(string $repository): array
    {
        $url = self::url($repository);

        try {
            $response = Http::timeout(self::TIMEOUT_SECONDS)
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'X-GitHub-Api-Version' => '2022-11-28',
                    // GitHub rejects requests without one, and an identifiable
                    // agent is the courteous way to consume a public API.
                    'User-Agent' => 'Convoy/'.config('app.version'),
                ])
                ->get($url, ['per_page' => 100]);
        } catch (Throwable $exception) {
            throw new UpdateCheckFailedException(
                __('Could not reach :url: :message', ['url' => $url, 'message' => $exception->getMessage()]),
                $exception,
            );
        }

        if (! $response->successful()) {
            throw new UpdateCheckFailedException(__(':url responded with HTTP :status.', ['url' => $url, 'status' => $response->status()]));
        }

        return collect((array) $response->json())
            ->filter(fn (mixed $release): bool => is_array($release)
                && self::isVersion((string) ($release['tag_name'] ?? ''))
                && ! ($release['draft'] ?? false))
            ->map(fn (array $release): array => [
                'version' => self::normalize($release['tag_name']),
                'url' => $release['html_url'] ?? null,
                'releasedAt' => $release['published_at'] ?? null,
                'prerelease' => ($release['prerelease'] ?? false) || self::isPrerelease($release['tag_name']),
            ])
            ->sort(fn (array $a, array $b): int => version_compare($b['version'], $a['version']))
            ->values()
            ->all();
    }

    /**
     * The newest release an installation running `$version` would take, which
     * can be the one it runs or an older one.
     *
     * @param  list<Release>  $releases  as {@see fetch()} returns them
     * @return Release|null
     */
    public static function newestFor(string $version, array $releases): ?array
    {
        $takesPrereleases = self::isPrerelease($version);

        return Arr::first($releases, fn (array $release): bool => $takesPrereleases || ! $release['prerelease']);
    }

    /** @throws UpdateCheckFailedException always: the repository lists nothing to compare with */
    public static function failEmpty(string $repository): never
    {
        throw new UpdateCheckFailedException(__(':url lists no release to compare with.', ['url' => self::url($repository)]));
    }

    /** Whether this reads as a version at all, rather than `canary` or a branch name. */
    public static function isVersion(string $version): bool
    {
        return preg_match('/^v?\d+\./i', $version) === 1;
    }

    public static function isPrerelease(string $version): bool
    {
        return preg_match('/^\d+(\.\d+)*-/', self::normalize($version)) === 1;
    }

    public static function isOlder(string $version, string $than): bool
    {
        return self::isVersion($version)
            && version_compare(self::normalize($version), self::normalize($than), '<');
    }

    /**
     * Tags are cut as `v4.6.1` but the embedded version is written without the
     * prefix, so both sides are stripped before `version_compare` sees them.
     * It already orders `4.6.1-rc.1` below `4.6.1`, which is what an install
     * running a release candidate should be told. What follows a `+` names a
     * build of the same version, and `version_compare` would call it older.
     */
    public static function normalize(string $version): string
    {
        return ltrim(Str::before(trim($version), '+'), 'vV');
    }

    private static function url(string $repository): string
    {
        return "https://api.github.com/repos/{$repository}/releases";
    }
}
