import { type Messages, i18n } from '@lingui/core'
import byteSize from 'byte-size'
import { type Locale as DateLocale, setDefaultOptions } from 'date-fns'
import { z } from 'zod'
import englishZod from 'zod/v4/locales/en.js'

import { messages as sourceMessages } from '../../locales/en/messages.po'
import { zodMessage } from './zod-messages.ts'

export const SOURCE_LOCALE = 'en'

// English ships in the entry chunk; every other catalog is its own lazy chunk.
const catalogs = import.meta.glob<{ messages: Messages }>([
    '../../locales/*/messages.po',
    '!../../locales/en/messages.po',
])

const catalogPath = (locale: string) => `../../locales/${locale}/messages.po`

type ZodLocale = () => Parameters<typeof z.config>[0]

// date-fns and Zod format in English unless a language has an entry here.
const dateLocales: Record<string, () => Promise<DateLocale>> = {
    'de': () => import('date-fns/locale/de').then(m => m.de),
    'es': () => import('date-fns/locale/es').then(m => m.es),
    'zh-CN': () => import('date-fns/locale/zh-CN').then(m => m.zhCN),
    'zh-TW': () => import('date-fns/locale/zh-TW').then(m => m.zhTW),
}
const zodLocales: Record<string, () => Promise<ZodLocale>> = {
    'de': () => import('zod/v4/locales/de.js').then(m => m.default),
    'es': () => import('zod/v4/locales/es.js').then(m => m.default),
    'zh-CN': () => import('zod/v4/locales/zh-CN.js').then(m => m.default),
    'zh-TW': () => import('zod/v4/locales/zh-TW.js').then(m => m.default),
}

/** The locale the page was served in, or English when there's no catalog for it. */
export const resolveLocale = (requested: string): string =>
    catalogPath(requested) in catalogs ? requested : SOURCE_LOCALE

/**
 * Loads the catalog and the date, number and validation wording for a locale, then makes it active.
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
    z.config({ ...(zodLocale ?? englishZod)(), customError: zodMessage })

    byteSize.defaultOptions({ locale })
    i18n.loadAndActivate({ locale, messages })

    return locale
}

// Named by script, the way Chinese readers pick between them. By region they would read
// "中文（中国）" and "中文（台灣）".
const scripts: Record<string, string> = {
    'zh-CN': 'zh-Hans',
    'zh-TW': 'zh-Hant',
}

/** A language's name in that language, e.g. "Deutsch" for `de`. */
export const localeName = (locale: string): string => {
    const name = new Intl.DisplayNames([locale], { type: 'language' }).of(
        scripts[locale] ?? locale
    )

    return name
        ? name.charAt(0).toLocaleUpperCase(locale) + name.slice(1)
        : locale
}
