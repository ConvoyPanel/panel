import { i18n } from '@lingui/core'
import byteSize from 'byte-size'

/** IEC byte formatting shared across the admin overview cards. */
export const bytes = (value: number) => {
    const { value: size, unit } = byteSize(value, {
        units: 'iec',
        precision: 1,
    })
    return `${size} ${unit}`
}

/** Thousands separators for counts. */
export const num = (value: number) => i18n.number(value)

/**
 * The fill for `LinearProgressBar`'s `indicatorClassName`: a meter keeps its
 * series colour until the resource runs hot, then turns red (Dashboard board:
 * 92% is red, 83% keeps its colour). 90% is also where a node shows up under
 * Needs attention, so the red bar and the attention row agree on what "hot"
 * means.
 */
export const meterFill = (percent: number, series: string) =>
    percent >= 90 ? 'bg-danger' : series
