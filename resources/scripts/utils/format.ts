import { i18n } from '@lingui/core'

/**
 * A number the way the panel's language writes it (1,234.5 or 1.234,5).
 * `fixed` keeps trailing zeros, for a figure that changes while it is read.
 *
 * Bytes go through `formatAmount`, or through `byteSize()`, which
 * `activateLocale` gives the language.
 */
export const formatNumber = (
    value: number,
    digits = 2,
    { fixed = false } = {}
) =>
    i18n.number(value, {
        maximumFractionDigits: digits,
        minimumFractionDigits: fixed ? digits : 0,
    })

const UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB']

/**
 * "614 GiB", "1.4 TiB", "2 TiB": a decimal only where it says something. The
 * space doesn't break. `App\Support\ByteSize` writes the emails the same way.
 */
export const formatAmount = (bytes: number) => {
    const step = Math.min(
        Math.floor(Math.log2(Math.max(1, bytes)) / 10),
        UNITS.length - 1
    )
    const value = bytes / 1024 ** step

    return `${i18n.number(value, { maximumFractionDigits: value >= 100 ? 0 : 1 })}\u00a0${UNITS[step]}`
}
