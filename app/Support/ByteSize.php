<?php

namespace App\Support;

use Illuminate\Support\Number;

/**
 * An amount of data the way the panel writes it: "614 GiB", "1.4 TiB", "2 TiB". A decimal only
 * where it says something. Matches `formatAmount` in features/bandwidth/monthly-traffic.ts.
 */
final class ByteSize
{
    private const UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];

    public static function format(int $bytes): string
    {
        $value = $bytes;
        $unit = 0;

        while ($value >= 1024 && $unit < count(self::UNITS) - 1) {
            $value /= 1024;
            $unit++;
        }

        return Number::format($value, maxPrecision: $value >= 100 ? 0 : 1, locale: app()->getLocale()).' '.self::UNITS[$unit];
    }
}
