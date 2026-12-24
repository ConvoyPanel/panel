<?php

namespace App\Support;

use App\Rules\NoBidiControls;

/**
 * Keeps a name from changing the direction of the text around it.
 *
 * The name goes between U+2068 (first strong isolate) and U+2069 (pop directional isolate),
 * which is what `<bdi>` does in a page. It works where an element can't go, such as a plain
 * text mail, and it sets the name's own direction from its first letter, so a name in Arabic still
 * reads right to left.
 *
 * Any isolate already in the name is dropped first. An unmatched one would close or open the
 * wrapper early and let an override inside the name run on past it. Embeddings and overrides
 * stay: the closing U+2069 ends them.
 */
final class Bidi
{
    /**
     * The name without any character that changes direction, for a line that is only text: mail
     * clients show the isolates in a subject as boxes.
     */
    public static function plain(?string $text): string
    {
        return $text === null ? '' : (preg_replace(NoBidiControls::PATTERN, '', $text) ?? $text);
    }

    public static function isolate(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        // preg_replace() gives null for text that isn't valid UTF-8, which goes through as it is.
        $text = preg_replace('/[\x{2066}-\x{2069}]/u', '', $text) ?? $text;

        return "\u{2068}{$text}\u{2069}";
    }
}
