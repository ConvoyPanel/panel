<?php

namespace App\Support\Jobs;

/**
 * How many queue workers this machine has room for.
 *
 * A worker takes about 60 MB, and Horizon starts more of them while jobs wait.
 * On a small server they used to take the memory the database and the panel
 * need, so together they may use a third of it.
 */
final class WorkerProcesses
{
    public const MOST = 60;

    public const FEWEST = 8;

    private const MEGABYTES_EACH = 60;

    /** Read by config/horizon.php, so it must not need the application. */
    public static function limit(): int
    {
        $memory = array_filter([
            self::fromMeminfo((string) @file_get_contents('/proc/meminfo')),
            // The container's own limit, "max" when it has none.
            (int) @file_get_contents('/sys/fs/cgroup/memory.max'),
        ]);

        return $memory === [] ? self::MOST : self::forMemory(min($memory));
    }

    public static function forMemory(int $bytes): int
    {
        return max(self::FEWEST, min(self::MOST, intdiv($bytes, 3 * self::MEGABYTES_EACH * 1024 ** 2)));
    }

    public static function fromMeminfo(string $meminfo): int
    {
        return preg_match('/^MemTotal:\s+(\d+) kB/m', $meminfo, $matches) === 1 ? (int) $matches[1] * 1024 : 0;
    }
}
