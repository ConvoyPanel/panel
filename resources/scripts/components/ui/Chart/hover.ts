import { createContext } from 'react'

/**
 * The moment the pointer is over in any chart of a `ChartGrid`, as epoch
 * milliseconds, so every chart in the grid shows its readout for the same
 * time at once. `null` when the pointer is over none of them.
 */
export interface ChartHover {
    time: number | null
    setTime: (time: number | null) => void
}

export const ChartHoverContext = createContext<ChartHover | null>(null)
