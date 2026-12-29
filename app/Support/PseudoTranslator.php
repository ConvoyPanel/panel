<?php

namespace App\Support;

use Illuminate\Translation\Translator;

/**
 * Laravel's translator, plus the pseudo-locale: in `en_XA` every message comes out as its English
 * with accents, so text that skipped `__()` is the text without them. Debug only.
 */
class PseudoTranslator extends Translator
{
    private const ACCENTS = [
        'a' => 'à', 'c' => 'ć', 'd' => 'ď', 'e' => 'ē', 'g' => 'ĝ', 'h' => 'ĥ', 'i' => 'ĩ', 'l' => 'ĺ',
        'n' => 'ń', 'o' => 'ō', 'r' => 'ŕ', 's' => 'ś', 't' => 'ţ', 'u' => 'ũ', 'w' => 'ŵ', 'y' => 'ŷ',
        'A' => 'À', 'C' => 'Ć', 'D' => 'Ď', 'E' => 'Ē', 'G' => 'Ĝ', 'H' => 'Ĥ', 'I' => 'Ĩ', 'L' => 'Ĺ',
        'N' => 'Ń', 'O' => 'Ō', 'R' => 'Ŕ', 'S' => 'Ś', 'T' => 'Ţ', 'U' => 'Ũ', 'W' => 'Ŵ', 'Y' => 'Ŷ',
    ];

    public function choice($key, $number, array $replace = [], $locale = null)
    {
        if (! self::isPseudo($locale ?: $this->locale)) {
            return parent::choice($key, $number, $replace, $locale);
        }

        // Laravel has no plural rule for `en_XA`, so the form is picked as English does.
        $number = is_countable($number) ? count($number) : $number;
        $line = $this->getSelector()->choose($this->get($key, [], $locale), $number, Locales::SOURCE);

        return $this->makeReplacements($line, ['count' => $number, ...$replace]);
    }

    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        if (! self::isPseudo($locale ?: $this->locale)) {
            return parent::get($key, $replace, $locale, $fallback);
        }

        $line = parent::get($key, [], Locales::SOURCE, $fallback);
        $isMessage = $line !== $key || isset($this->loaded['*']['*'][Locales::SOURCE][$key]);

        // Validation asks for keys that may not exist and tells by getting the key back.
        if (! $isMessage) {
            return $line;
        }

        if (is_array($line)) {
            array_walk_recursive($line, function (&$text) use ($replace) {
                $text = $this->makeReplacements(self::accent((string) $text), $replace);
            });

            return $line;
        }

        return $this->makeReplacements(self::accent($line), $replace);
    }

    private static function isPseudo(string $locale): bool
    {
        return $locale === Locales::toLaravel(Locales::PSEUDO);
    }

    /** Leaves `:placeholders` as they are. */
    private static function accent(string $line): string
    {
        return (string) preg_replace_callback(
            '/:\w+|[^:]+/u',
            fn (array $match): string => str_starts_with($match[0], ':') ? $match[0] : strtr($match[0], self::ACCENTS),
            $line,
        );
    }
}
