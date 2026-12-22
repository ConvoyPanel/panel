import { type Messages, i18n } from '@lingui/core'
import { type Locale as DateLocale, setDefaultOptions } from 'date-fns'
import { z } from 'zod'
import englishZod from 'zod/v4/locales/en.js'

import { messages as sourceMessages } from '../../locales/en/messages.po'

export const SOURCE_LOCALE = 'en'

// English ships in the entry chunk; every other catalog is its own lazy chunk.
const catalogs = import.meta.glob<{ messages: Messages }>([
    '../../locales/*/messages.po',
    '!../../locales/en/messages.po',
])

const catalogPath = (locale: string) => `../../locales/${locale}/messages.po`

// date-fns and Zod format in English unless a language has an entry here, e.g.
// `de: () => import('date-fns/locale/de').then(m => m.de)` and
// `de: () => import('zod/v4/locales/de.js').then(m => m.default)`.
const dateLocales: Record<string, () => Promise<DateLocale>> = {}
const zodLocales: Record<
    string,
    () => Promise<() => Parameters<typeof z.config>[0]>
> = {}

/** The locale the page was served in, or English when there's no catalog for it. */
export const resolveLocale = (requested: string): string =>
    catalogPath(requested) in catalogs ? requested : SOURCE_LOCALE

/**
 * Loads the catalog and the date and validation wording for a locale, then makes it active.
 * Called once before the first render: changing language reloads the page.
 */
export const activateLocale = async (requested: string): Promise<string> => {
    const locale = resolveLocale(requested)

    const [messages, dateLocale, zodLocale] = await Promise.all([
        locale === SOURCE_LOCALE
            ? sourceMessages
            : catalogs[catalogPath(locale)]().then(m => m.messages),
        dateLocales[locale]?.(),
        zodLocales[locale]?.(),
    ])

    if (dateLocale) setDefaultOptions({ locale: dateLocale })
    // Zod sets its English messages on import, but a production build drops that call and every
    // error without its own message reads "Invalid input".
    z.config((zodLocale ?? englishZod)())

    i18n.loadAndActivate({ locale, messages })

    return locale
}

/** A language's name in that language, e.g. "Deutsch" for `de`. */
export const localeName = (locale: string): string =>
    new Intl.DisplayNames([locale], { type: 'language' }).of(locale) ?? locale
