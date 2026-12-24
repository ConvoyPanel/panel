<?php

namespace App\Support\OpenApi;

use Illuminate\Support\Str;

/**
 * What a comment in the code says to somebody who calls the API.
 *
 * Scramble takes a field's description from the comment above it, and those are written for
 * whoever changes the code. This keeps the sentences at the start that state a fact about the
 * field, up to the first one about how the panel is built, and drops the comment if that is the
 * first sentence. ReferenceText has the texts that can't be left to a comment.
 */
final class PublicText
{
    private const MAX_SENTENCES = 2;

    private const MAX_LENGTH = 260;

    /** Anything here is about the code, the panel's pages, or why something was done. */
    private const INTERNAL = [
        '/\{@|::|\(\)|->|\$[a-z_]|--|\.php\b|\bdocs\/|#\d/i',
        '/\b[A-Z][a-z]+[A-Za-z]*(?:Request|Service|Controller|Data|Job|Middleware|Rule|Model|Resource|Policy|Settings|Status|Reason|Scope)\b/',
        '/\b(?:PHP|SQL|UI|SPA|TypeScript|Laravel|laravel-data|Spatie|Eloquent|Scramble|Inertia|React|enum|nginx|Redis|Postgres(?:QL)?|MySQL)\b/i',
        '/\b(?:front ?end|back ?end|form|screen|page|dialog|modal|wizard|button|sidebar|tab|badge|chip|table|column|row|select|picker|popover|tooltip|toast|dropdown|checkbox|spinner|card|banner)s?\b/i',
        '/\b(?:deliberate(?:ly)?|on purpose|otherwise|rather than|instead|so that|because|hence|see|we|us|our|here|above|below|mirrors?|same as|nobody|somebody|anybody|would|cast|casts|validated?|validation|validator|controller|middleware|payload shape|cache[ds]?|quer(?:y|ies)|migration table|regression|legacy)\b/i',
    ];

    public static function from(?string $comment): string
    {
        // An enum's cases come after its own description as a table.
        [$text, $table] = array_pad(preg_split('/^\s*\|/m', trim((string) $comment), 2) ?: [], 2, null);

        return trim(self::sentences($text).($table === null ? '' : "\n\n".self::cases('|'.$table)));
    }

    private static function sentences(string $text): string
    {
        $paragraph = Str::squish(preg_split('/\n\s*\n/', trim($text))[0] ?? '');
        $kept = '';

        foreach (array_slice(preg_split('/(?<=[.?!])\s+(?=[A-Z`"])/', $paragraph) ?: [], 0, self::MAX_SENTENCES) as $sentence) {
            if (self::isInternal($sentence) || strlen($kept.$sentence) > self::MAX_LENGTH) {
                break;
            }

            $kept .= ($kept === '' ? '' : ' ').$sentence;
        }

        return $kept === '' || preg_match('/[.?!:]$/', $kept) === 1 ? $kept : $kept.'.';
    }

    public static function isInternal(string $text): bool
    {
        foreach (self::INTERNAL as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The table of an enum's cases, without the ones whose comment is about the code. */
    private static function cases(string $table): string
    {
        $lines = preg_split('/\n(?=\s*\|)/', trim($table)) ?: [];
        $kept = [];

        foreach (array_slice($lines, 2) as $line) {
            [$case, $description] = array_pad(explode('<br/>', trim($line, " |\n"), 2), 2, '');

            if (($text = self::sentences($description)) !== '') {
                $kept[] = '| '.trim($case, ' |').' <br/> '.$text.' |';
            }
        }

        return $kept === [] ? '' : implode("\n", [...array_slice($lines, 0, 2), ...$kept]);
    }
}
