import { i18n } from '@lingui/core'
import byteSize from 'byte-size'

/**
 * A chart's value axis: what the top gridline stands for, and the five tick
 * labels from the top gridline down to the baseline (100, 75, 50, 25 and 0
 * percent of the height). Every tick carries its unit.
 */
export interface ChartAxis {
    max: number
    ticks: string[]
}

const IEC_UNITS = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB']

const formatNumber = (value: number) =>
    value.toLocaleString(i18n.locale, { maximumFractionDigits: 2 })

const quarters = (max: number, label: (value: number) => string) =>
    [4, 3, 2, 1, 0].map(step => label((max * step) / 4))

/**
 * The smallest step of 1, 2 or 5 times a power of ten that is at least
 * `value`. Four of them make the axis, so every tick is a round number.
 */
const niceStep = (value: number, floor: number) => {
    if (!(value > floor)) return floor

    const magnitude = 10 ** Math.floor(Math.log10(value))
    const step = [1, 2, 5, 10].find(m => m * magnitude >= value - 1e-9) ?? 10

    return step * magnitude
}

/**
 * A percentage axis that follows the data: 0 to 80% for a 58% peak, 0 to 4%
 * for a guest that barely moves. Never past 100%.
 */
export const percentAxis = (dataMax: number): ChartAxis => {
    const step = Math.min(niceStep(dataMax / 4, 1), 25)
    const max = step * 4

    return { max, ticks: quarters(max, value => `${formatNumber(value)}%`) }
}

/**
 * A byte axis with a fixed top, such as a memory allocation, in quarters and
 * in the unit `byte-size` picks for the top (8, 6, 4, 2 and 0 GiB).
 */
export const bytesAxis = (max: number): ChartAxis => {
    if (!(max > 0)) return byteRateAxis(0, '')

    const { unit } = byteSize(max, { units: 'iec' })
    const factor = 1024 ** Math.max(IEC_UNITS.indexOf(unit), 0)

    return {
        max,
        ticks: quarters(
            max,
            value => `${formatNumber(value / factor)} ${unit}`
        ),
    }
}

/**
 * A byte axis that follows the data, for rates (`suffix` is `/s`). The unit
 * is chosen once for the whole axis so the ticks read in one unit, and moves
 * up a unit rather than print a four-digit number.
 */
export const byteRateAxis = (dataMax: number, suffix = '/s'): ChartAxis => {
    let index = 0
    while (
        index < IEC_UNITS.length - 1 &&
        dataMax >= 1024 ** (index + 1) * 0.98
    ) {
        index++
    }

    const build = (unitIndex: number) => {
        const factor = 1024 ** unitIndex
        // Half a byte is not a thing, so the byte unit steps in whole bytes.
        const step = niceStep(dataMax / factor / 4, unitIndex === 0 ? 1 : 0.1)

        return { factor, top: step * 4 }
    }

    let { factor, top } = build(index)
    if (top >= 1000 && index < IEC_UNITS.length - 1) {
        index++
        ;({ factor, top } = build(index))
    }

    const unit = IEC_UNITS[index]

    return {
        max: top * factor,
        ticks: quarters(
            top,
            value => `${formatNumber(value)} ${unit}${suffix}`
        ),
    }
}
