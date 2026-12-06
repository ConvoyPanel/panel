import { ReactNode } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { LinearProgressBar } from '@/components/ui/Progress'

import { bytes, meterFill, num } from './overview-helpers'

type OverviewData = App.Data.Admin.Overview.OverviewData

/**
 * One resource: the label on the left, the figures on the right, a meter in
 * the series colour under them (red once it runs hot), and an optional line
 * of detail under the meter. A resource with nothing to measure against
 * shows "None" and no meter: an empty bar would claim "nothing in use".
 */
const CapacityRow = ({
    label,
    figure,
    of,
    percent,
    series,
    detail,
}: {
    label: string
    /** Omitted when there is no total to measure against. */
    figure?: string
    of?: string
    percent: number
    series: string
    detail?: ReactNode
}) => (
    <div className={'flex flex-col justify-center gap-2 px-4 pt-3 pb-3.5'}>
        <div className={'flex items-baseline justify-between gap-3'}>
            <span className={'text-muted-foreground'}>{label}</span>
            {figure === undefined ? (
                <span className={'text-muted-foreground'}>None</span>
            ) : (
                <span className={'text-right tabular-nums'}>
                    <span className={'text-foreground font-medium'}>
                        {figure}
                    </span>{' '}
                    <span className={'text-hint text-muted-foreground'}>
                        {of}
                    </span>
                </span>
            )}
        </div>
        {figure !== undefined && (
            <LinearProgressBar
                value={Math.min(percent, 100)}
                aria-label={`${label}: ${Math.round(percent)}%`}
                indicatorClassName={meterFill(percent, series)}
            />
        )}
        {detail && (
            <span className={'text-hint text-muted-foreground'}>{detail}</span>
        )}
    </div>
)

const FleetCapacityCard = ({ data }: { data: OverviewData }) => {
    const { memory, storage, addresses } = data

    return (
        <Card>
            <CardHeader>
                <CardTitle>Fleet capacity</CardTitle>
            </CardHeader>
            <CardContent variant={'rows'}>
                <CapacityRow
                    label={'Memory allocated'}
                    series={'bg-chart-memory'}
                    figure={
                        memory.total > 0 ? bytes(memory.allocated) : undefined
                    }
                    of={`of ${bytes(memory.total)}`}
                    percent={memory.percent}
                />
                <CapacityRow
                    label={'Storage allocated'}
                    series={'bg-chart-disk'}
                    figure={
                        storage.total > 0 ? bytes(storage.allocated) : undefined
                    }
                    of={`of ${bytes(storage.total)}`}
                    percent={storage.percent}
                />
                <CapacityRow
                    label={'IP addresses'}
                    series={'bg-chart-cpu'}
                    figure={
                        addresses.total > 0
                            ? `${num(addresses.assigned)} / ${num(addresses.total)}`
                            : undefined
                    }
                    of={'assigned'}
                    percent={addresses.percent}
                    detail={
                        addresses.total > 0 &&
                        `${num(addresses.pools)} ${addresses.pools === 1 ? 'pool' : 'pools'} · ${num(addresses.available)} available`
                    }
                />
            </CardContent>
        </Card>
    )
}

export default FleetCapacityCard
