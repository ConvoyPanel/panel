<?php

namespace App\Support\Database;

use App\Support\MacAddress;
use Carbon\CarbonInterface;
use Exception;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A request value as a Postgres column of a given type would hold it, or null
 * when the column would refuse it.
 *
 * Postgres compares a typed column with text by converting the text, and fails
 * the query when it can't (`abc` as a bigint, `maybe` as a boolean). A value
 * that comes back null here can't be in the column, so a query for it can
 * match nothing without asking the database.
 */
final class ColumnValue
{
    private const ISO_8601 = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}(?::?\d{2})?)?)?$/i';

    public static function bigint(mixed $value): ?int
    {
        return self::int($value, PHP_INT_MIN, PHP_INT_MAX);
    }

    public static function integer(mixed $value): ?int
    {
        return self::int($value, -2147483648, 2147483647);
    }

    public static function boolean(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_string($value)
            ? filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
    }

    public static function uuid(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    public static function inet(mixed $value): ?string
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : null;
    }

    public static function macaddr(mixed $value): ?string
    {
        return is_string($value) && MacAddress::isValid($value) ? MacAddress::normalize($value) : null;
    }

    /**
     * A point in time, in the app's timezone, which is the one timestamp
     * columns are written in. One given with an offset is converted to it.
     *
     * Only an ISO 8601 date, with or without a time and offset. Carbon reads
     * more than Postgres does: `1.5` as a Unix time, `a` as a military
     * timezone's now.
     */
    public static function timestamp(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || ! preg_match(self::ISO_8601, $value)) {
            return null;
        }

        try {
            $time = Carbon::parse($value);
        } catch (Exception) {
            return null;
        }

        // PHP rolls 2026-02-31 over into March, where Postgres refuses it.
        if ($time->format('Y-m-d') !== substr($value, 0, 10)) {
            return null;
        }

        $time->setTimezone(config('app.timezone'));

        return $time->year >= 1 ? $time : null;
    }

    private static function int(mixed $value, int $min, int $max): ?int
    {
        // Not a bool: filter_var() would read true as 1.
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        return filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => $min, 'max_range' => $max],
            'flags' => FILTER_NULL_ON_FAILURE,
        ]);
    }
}
