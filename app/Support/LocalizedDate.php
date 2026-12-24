<?php

namespace App\Support;

use Carbon\CarbonInterface;
use IntlDateFormatter;
use IntlDatePatternGenerator;

/**
 * A date as text in the language of the message it is for, such as an email.
 */
final class LocalizedDate
{
    /** "January 23", "23. Januar" */
    public static function day(CarbonInterface $date): string
    {
        return self::format($date, 'MMMMd');
    }

    /** "January 23, 2027", "23. Januar 2027" */
    public static function full(CarbonInterface $date): string
    {
        return self::format($date, 'yMMMMd');
    }

    /** @param  string  $fields  What it shows. The locale decides the order and what goes between. */
    private static function format(CarbonInterface $date, string $fields): string
    {
        $locale = app()->getLocale();
        $pattern = (new IntlDatePatternGenerator($locale))->getBestPattern($fields);

        return (string) IntlDateFormatter::formatObject($date->toDateTime(), $pattern ?: null, $locale);
    }
}
