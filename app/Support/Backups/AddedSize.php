<?php

namespace App\Support\Backups;

/**
 * How many bytes a backup added to a Proxmox Backup Server, from the end of its vzdump log.
 *
 *     INFO: backup is sparse: 200.00 MiB (36%) total zero data
 *     INFO: backup was done incrementally, reused 9.66 GiB (96%)
 *     INFO: transferred 544.00 MiB in 2 seconds (272.0 MiB/s)
 *
 * "Reused" is out of the full size: what the backup before it already had, and empty space.
 * "Transferred" is what was read, empty space included. Each line gives an upper bound, and the
 * lower one is taken: a disk of a TiB is reported in steps of 10 GiB, but what was read of it is
 * more exact when little changed. Proxmox leaves out a line that would say zero.
 */
final class AddedSize
{
    private const UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];

    /**
     * @param  iterable<object{text: string}>  $logs
     * @param  int  $size  the backup's full size
     * @return ?int null when the log doesn't tell
     */
    public static function fromLog(iterable $logs, int $size): ?int
    {
        $zero = $reused = $transferred = null;

        // The summary comes last, after anything the guest's agent could have put in the log.
        foreach ($logs as $log) {
            $zero = self::match('/^INFO: backup is sparse: (\S+) (\w+) \(\d+%\) total zero data$/', $log->text) ?? $zero;
            $reused = self::match('/^INFO: backup was done incrementally, reused (\S+) (\w+) \(\d+%\)$/', $log->text) ?? $reused;
            $transferred = self::match('/^INFO: transferred (\S+) (\w+) in \S+ seconds/', $log->text) ?? $transferred;
        }

        $bounds = array_filter([
            $reused === null ? null : $size - $reused[0],
            $transferred === null ? null : $transferred[1] - ($zero[0] ?? 0),
        ], fn (?int $bound): bool => $bound !== null);

        return $bounds === [] ? null : max(0, min([$size, ...$bounds]));
    }

    /**
     * The least and the most a figure can stand for, as Proxmox rounds it to two decimals.
     *
     * @return ?array{int, int}
     */
    private static function match(string $pattern, string $line): ?array
    {
        if (preg_match($pattern, trim($line), $matches) !== 1 || ! is_numeric($matches[1])) {
            return null;
        }

        $power = array_search($matches[2], self::UNITS, true);

        if ($power === false) {
            return null;
        }

        $unit = 1024 ** $power;
        $error = $power === 0 ? 0 : 0.005 * $unit;
        $value = (float) $matches[1] * $unit;

        return [max(0, (int) floor($value - $error)), (int) ceil($value + $error)];
    }
}
