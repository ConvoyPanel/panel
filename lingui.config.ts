import { defineConfig } from '@lingui/cli'
import { formatter } from '@lingui/format-po'

// Keep `locales` in step with App\Support\Locales: each tag there needs a catalog here.
export default defineConfig({
    sourceLocale: 'en',
    // en-XA is the pseudo-locale: English with accents and padding, so text that skipped
    // translation, and layouts that break on longer words, stand out. Offered only in debug mode.
    locales: ['en', 'de', 'es', 'zh-CN', 'zh-TW', 'en-XA'],
    pseudoLocale: 'en-XA',
    fallbackLocales: { default: 'en' },
    catalogs: [
        {
            path: '<rootDir>/resources/locales/{locale}/messages',
            include: ['<rootDir>/resources/scripts'],
            exclude: [
                '<rootDir>/resources/scripts/wayfinder/**',
                '<rootDir>/resources/scripts/routeTree.gen.ts',
                '<rootDir>/resources/scripts/types/generated.d.ts',
            ],
        },
    ],
    // Without line numbers, moving code doesn't rewrite the catalog.
    format: formatter({ lineNumbers: false }),
})
