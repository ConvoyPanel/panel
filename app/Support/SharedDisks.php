<?php

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * Finds the storages of one node that are on the same disk.
 *
 * Every directory on a file system reports all of that file system, and two
 * storages on one pool all of the pool, so adding them up counts it as often
 * as it has storages. Proxmox doesn't say which share one, but they report the
 * same size and the same use, down to what was written between two readings.
 * Two that are empty can as well be two new disks, and are counted as such.
 */
final class SharedDisks
{
    private const TOLERANCE_BYTES = 16 * 1048576;

    /**
     * One reading for each disk.
     *
     * @param  Collection<array-key, array{total: int, used: int}>  $readings  of one node
     * @return Collection<int, array{total: int, used: int}>
     */
    public static function once(Collection $readings): Collection
    {
        return $readings
            ->sortBy([['total', 'asc'], ['used', 'asc']])
            ->values()
            ->reduce(function (Collection $disks, array $reading) {
                $last = $disks->last();
                $isSame = $last !== null
                    && $last['total'] === $reading['total']
                    && $reading['used'] > self::TOLERANCE_BYTES
                    && $reading['used'] - $last['used'] <= self::TOLERANCE_BYTES;

                return $isSame ? $disks : $disks->push($reading);
            }, new Collection);
    }
}
