<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The languages the panel is offered in, by BCP 47 tag (`pt-BR`, not Laravel's `pt_BR`).
 *
 * Each tag needs a frontend catalog at `resources/locales/<tag>/messages.po` and an entry in
 * `lingui.config.ts`. LocalesTest checks the first.
 */
final class Locales
{
    /** The language the code is written in, and what every other one falls back to. */
    public const SOURCE = 'en';

    /** English with accents and padding, to spot text that skipped translation. Debug only. */
    public const PSEUDO = 'en-XA';

    /** @var list<string> */
    public const SHIPPED = [self::SOURCE];

    /**
     * What a person can pick on their profile.
     *
     * @return list<string>
     */
    public static function selectable(): array
    {
        return config('app.debug') ? [...self::SHIPPED, self::PSEUDO] : self::SHIPPED;
    }

    /** The panel's default: APP_LOCALE when it's a selectable language, else English. */
    public static function default(): string
    {
        $configured = str_replace('_', '-', (string) config('app.default_locale'));

        return in_array($configured, self::selectable(), true) ? $configured : self::SOURCE;
    }

    /**
     * The first of the browser's languages the panel has, matching `de-AT` to `de` when only
     * `de` ships. Null when none match.
     */
    public static function fromBrowser(Request $request): ?string
    {
        $selectable = self::selectable();

        foreach ($request->getLanguages() as $tag) {
            $tag = str_replace('_', '-', $tag);

            foreach ($selectable as $locale) {
                if (strcasecmp($locale, $tag) === 0) {
                    return $locale;
                }
            }

            $language = strtolower(strtok($tag, '-'));

            if (in_array($language, $selectable, true)) {
                return $language;
            }
        }

        return null;
    }

    /** The name Laravel's translator and its lang files use for a tag. */
    public static function toLaravel(string $locale): string
    {
        return str_replace('-', '_', $locale);
    }
}
