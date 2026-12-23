<?php

namespace App\Support;

/** Names joined for a sentence: `a`, `a and b`, `a, b and c`. */
final class NameList
{
    /** @param  iterable<int, string>  $names */
    public static function join(iterable $names): string
    {
        $names = collect($names)->values();

        if ($names->count() < 2) {
            return (string) $names->first();
        }

        $last = $names->pop();

        return __(':names and :last', ['names' => $names->join(__(', ')), 'last' => $last]);
    }
}
