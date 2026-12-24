import { i18n } from '@lingui/core'

/**
 * A number the way the panel's language writes it (1,234.5 or 1.234,5).
 * `fixed` keeps trailing zeros, for a figure that changes while it is read.
 *
 * Bytes go through `byteSize()`, which `activateLocale` gives the language.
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
