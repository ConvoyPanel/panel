import { Trans } from '@lingui/react/macro'

import type { MetricChartSeries } from './MetricChart.tsx'

interface Props {
    from: string
    to: string
    series: MetricChartSeries[]
    formatValue: (value: number) => string
}

/** What the plot shows, for a screen reader: it is only a picture otherwise. */
const ChartSummary = ({ from, to, series, formatValue }: Props) => (
    <div className={'sr-only'}>
        {series.map(({ label, values }) => {
            const known = values.filter(Number.isFinite)

            if (known.length === 0) return null

            const low = formatValue(Math.min(...known))
            const high = formatValue(Math.max(...known))

            return (
                <p key={label}>
                    <Trans>
                        {label} from {from} to {to}: lowest {low}, highest{' '}
                        {high}
                    </Trans>
                </p>
            )
        })}
    </div>
)

export default ChartSummary
