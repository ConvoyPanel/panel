/**
 * Generates the email theme from the panel's own tokens.
 *
 * `resources/scripts/app.css` is the single source of truth for the palette,
 * but little in it can be handed to an email client as-is: the values are
 * referenced through `var()` (Gmail strips custom properties), and the lines
 * are translucent (`--edge`, `--hairline`), which cannot be relied on to composite
 * over a table cell. So the panel's tokens are read, resolved, flattened
 * against their known surface, and written out as literal hex.
 *
 * Run via `npm run tokens` in this directory; the output is committed so a
 * plain `maizzle build` never depends on the panel's CSS being present.
 */
import { converter, formatHex, parse } from 'culori'
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))
const APP_CSS = resolve(here, '../../resources/scripts/app.css')
const OUT = resolve(here, '../css/tokens.css')

const toRgb = converter('rgb')

/** Pull one `:root`-style block's custom properties into a flat map. */
const readBlock = (css, selector) => {
    // The block we want is the first `<selector> {` at the top of a @layer, and
    // it contains no nested braces, so a non-greedy match to the first `}` is
    // enough — a real CSS parser here would only buy us trouble.
    const match = css.match(
        new RegExp(`${selector}\\s*\\{([\\s\\S]*?)\\n\\s*\\}`, 'm')
    )

    if (!match) throw new Error(`No ${selector} block in app.css`)

    return Object.fromEntries(
        [...match[1].matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)].map(
            ([, name, value]) => [name, value.trim()]
        )
    )
}

/** `--label: var(--muted-foreground)` — follow the chain to a real colour. */
const deref = (vars, value, depth = 0) => {
    if (depth > 10) throw new Error(`Cyclic var() chain at ${value}`)

    const ref = value.match(/^var\((--[\w-]+)\)$/)

    if (!ref) return value
    if (!vars[ref[1]]) throw new Error(`Missing token ${ref[1]}`)

    return deref(vars, vars[ref[1]], depth + 1)
}

/**
 * Flatten alpha against an opaque backdrop. Email gets one composited hex
 * instead of a colour that needs the client to blend correctly — Outlook
 * renders `rgba()` as fully opaque, so a 10% ring would arrive at 100%.
 */
const over = (fg, bg) => {
    const f = toRgb(fg)
    const b = toRgb(bg)
    const a = f.alpha ?? 1

    return formatHex({
        mode: 'rgb',
        r: f.r * a + b.r * (1 - a),
        g: f.g * a + b.g * (1 - a),
        b: f.b * a + b.b * (1 - a),
    })
}

/** Same colour, forced to a given alpha, then composited. */
const mix = (fg, bg, alpha) => over({ ...toRgb(fg), alpha }, bg)

const buildTheme = (vars, trayRing) => {
    const get = name => {
        const raw = vars[name]

        if (!raw) throw new Error(`Missing token ${name}`)

        const parsed = parse(deref(vars, raw))

        if (!parsed) throw new Error(`Unparseable token ${name}: ${raw}`)

        return parsed
    }

    // `formatHex` drops alpha without a word, so a token that turns translucent
    // in app.css has to fail here rather than arrive at full strength.
    const opaque = name => {
        const colour = get(name)

        if ((colour.alpha ?? 1) < 1) {
            throw new Error(`${name} is translucent; composite it with over()`)
        }

        return formatHex(colour)
    }

    const tray = get('--tray')
    const card = get('--card')

    return {
        // Opaque in app.css.
        '--color-canvas': opaque('--background'),
        '--color-foreground': opaque('--foreground'),
        '--color-muted-foreground': opaque('--muted-foreground'),
        '--color-tray': opaque('--tray'),
        '--color-card': opaque('--card'),
        '--color-primary': opaque('--primary'),
        '--color-primary-foreground': opaque('--primary-foreground'),

        // Translucent lines in app.css, composited over what they sit on.
        // The card's ring falls on the tray around it, a row's divider on the
        // card.
        '--color-card-ring': over(get('--edge'), tray),
        '--color-border': over(get('--border'), card),

        // `--elevation-tray` is an inset shadow, not a colour: a soft dark edge
        // in light mode and a 10% white line in dark. Drawn as a 1px border.
        '--color-tray-ring': mix(trayRing.color, tray, trayRing.alpha),
    }
}

const css = readFileSync(APP_CSS, 'utf8')
const light = buildTheme(readBlock(css, ':root'), {
    color: '#000000',
    alpha: 0.06,
})
// `.dark` only overrides, so a token it leaves out keeps its light definition.
const dark = buildTheme(
    { ...readBlock(css, ':root'), ...readBlock(css, '\\.dark') },
    { color: '#ffffff', alpha: 0.1 }
)

const declarations = (theme, indent) =>
    Object.entries(theme)
        .map(([name, value]) => `${indent}${name}: ${value};`)
        .join('\n')

/*
 * Dark mode cannot be done the way the panel does it.
 *
 * In the app, `.dark` swaps the value behind `--card` and every utility follows
 * because the utilities reference the variable at runtime. Maizzle resolves
 * those variables to literal hex at build time — that resolution is the entire
 * reason the palette is usable in an inbox at all — so by the time the
 * email exists there is no variable left to swap. Redefining `--color-card`
 * inside a media query compiles to nothing.
 *
 * So the dark palette ships as its own set of named tokens and is applied with
 * Tailwind's `dark:` variant, which in v4 is already `prefers-color-scheme`.
 * Media-query rules cannot be inlined, so juice leaves them in a `<style>`
 * block, which is exactly where they need to be.
 */
const suffixed = theme =>
    Object.fromEntries(
        Object.entries(theme).map(([name, value]) => [`${name}-dark`, value])
    )

writeFileSync(
    OUT,
    `/*
 * GENERATED — do not edit. Run \`npm run tokens\` from emails/ to refresh.
 *
 * Source: resources/scripts/app.css (:root and .dark). var() resolved to hex
 * and alpha composited against its surface, because neither survives the trip
 * to an email client. See scripts/build-tokens.mjs for why each derived token
 * exists and why the dark set is a parallel palette rather than an override.
 *
 * Use as \`bg-card dark:bg-card-dark\`. Apple Mail and Outlook mac/iOS honour
 * the variant; Outlook Windows ignores it and gets the light palette; the
 * Gmail app force-inverts regardless. The light palette is the real design.
 */
@theme {
${declarations(light, '    ')}

${declarations(suffixed(dark), '    ')}

    --font-sans:
        'Geist', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto,
        'Helvetica Neue', Arial, sans-serif;

    /* --radius-tray, --radius-card and --radius-control in app.css. */
    --radius-tray: 12px;
    --radius-card: 8px;
    --radius-control: 8px;
}
`
)

const changed = Object.entries(light).filter(
    ([name, value]) => dark[name] !== value
).length

console.log(
    `tokens: ${Object.keys(light).length} light + ${Object.keys(dark).length} dark written, ${changed} differ between modes`
)
