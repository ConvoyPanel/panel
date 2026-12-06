import { cn } from '@/utils'
import { Area, AreaChart } from 'recharts'

import ChartContainer from '@/components/ui/Chart/ChartContainer'

/**
 * A small trend line for the dashboard's metric tiles.
 *
 * `color` is a CSS colour: faint grey by default, as on the Dashboard board,
 * where the tiles are counts rather than one resource; a resource's series
 * token (`var(--chart-memory)`) when the line is that resource. Not
 * `var(--primary)`: primary is ink now, and an ink line reads as text.
 */
const Sparkline = ({
    series,
    color = 'var(--faint)',
    className,
}: {
    series: number[]
    color?: string
    className?: string
}) => {
    if (series.length < 2) {
        return null
    }

    const data = series.map((value, index) => ({ index, value }))

    return (
        <ChartContainer
            config={{ value: { color } }}
            className={cn('pointer-events-none block', className)}
        >
            <AreaChart
                data={data}
                margin={{ top: 2, right: 0, bottom: 0, left: 0 }}
            >
                <Area
                    activeDot={false}
                    isAnimationActive={false}
                    type='monotone'
                    dataKey='value'
                    stroke='var(--color-value)'
                    strokeWidth={1.5}
                    fill='var(--color-value)'
                    fillOpacity={0.1}
                    dot={false}
                />
            </AreaChart>
        </ChartContainer>
    )
}

export default Sparkline
