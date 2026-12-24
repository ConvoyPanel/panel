import { createContext, useCallback, useMemo, useState } from 'react'

/**
 * The moment the pointer is over in any chart of a `ChartGrid`, as epoch
 * milliseconds, so every chart in the grid shows its readout for the same
 * time at once. `null` when the pointer is over none of them.
 */
export interface ChartHover {
    time: number | null
    /** A finger put it there, so the readouts keep clear of the finger. */
    touch: boolean
    setTime: (time: number | null, touch?: boolean) => void
}

export const ChartHoverContext = createContext<ChartHover | null>(null)

export const useChartHover = (): ChartHover => {
    const [hover, setHover] = useState<{ time: number | null; touch: boolean }>(
        { time: null, touch: false }
    )
    const setTime = useCallback(
        (time: number | null, touch = false) => setHover({ time, touch }),
        []
    )

    return useMemo(() => ({ ...hover, setTime }), [hover, setTime])
}
