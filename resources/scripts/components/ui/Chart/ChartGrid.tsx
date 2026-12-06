import { cn } from '@/utils'
import { HTMLAttributes, useMemo, useState } from 'react'

import { ChartHoverContext } from './hover.ts'

interface ChartGridProps extends HTMLAttributes<HTMLDivElement> {
    /**
     * `2` is the overview's 2 by 2 grid, one column on a narrow page. `1`
     * stacks every chart at full width.
     */
    columns?: 1 | 2
}

/**
 * `MetricChart` cells side by side with hairlines between them, drawn as
 * inset shadows so they take no space (Main board, Usage). Goes inside a
 * `CardContent variant='flush'`, whose corners it clips to.
 *
 * Two columns from a 672px content area (the AppLayout container), one below.
 * In two columns the even cells draw the line on their left and every cell
 * after the first row the line on its top; the compound selector is more
 * specific, so the fourth cell gets both.
 *
 * The charts share one hover: pointing at a moment in any of them shows the
 * readout for that moment in all of them.
 */
const ChartGrid = ({ columns = 2, className, ...props }: ChartGridProps) => {
    const [time, setTime] = useState<number | null>(null)
    const hover = useMemo(() => ({ time, setTime }), [time])

    return (
        <ChartHoverContext.Provider value={hover}>
            <div
                data-slot={'chart-grid'}
                className={cn(
                    'grid grid-cols-1 overflow-hidden rounded-[inherit]',
                    '[&>*+*]:shadow-[inset_0_1px_0_var(--hairline)]',
                    columns === 2 &&
                        '@2xl:grid-cols-2 @2xl:[&>*:nth-child(2n)]:shadow-[inset_1px_0_0_var(--hairline)] @2xl:[&>*:nth-child(2n):nth-child(n+3)]:shadow-[inset_1px_0_0_var(--hairline),inset_0_1px_0_var(--hairline)] @2xl:[&>*:nth-child(n+3)]:shadow-[inset_0_1px_0_var(--hairline)]',
                    className
                )}
                {...props}
            />
        </ChartHoverContext.Provider>
    )
}

export default ChartGrid
