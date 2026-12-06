import {
    type LiveUsage,
    type UsageSource,
    rangeLabels,
    useHeldValue,
    useServerUsage,
} from '@/features/servers/components/client/Overview/usage.ts'
import type { TimeRange } from '@/features/servers/detail/api.ts'
import type { Server } from '@/types/server'
import { useState } from 'react'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import { ChartGrid, MetricChart } from '@/components/ui/Chart'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

interface Props {
    uuid: string
    server: Server | undefined
    live: LiveUsage | undefined
    liveUnknown: boolean
    /** The ranges offered, shortest first; the first is the default. */
    ranges?: TimeRange[]
    size?: 'default' | 'lg'
    columns?: 1 | 2
    /** `admin` on the admin overview (see `useServerUsage`). */
    source?: UsageSource
}

/**
 * The Usage tray: every metric at once, one range control for all four. The
 * overview (Main board) shows it as a 2 by 2 grid over the last week; the
 * Graphs tab as one tall column over every range the API keeps.
 */
const UsageCard = ({
    uuid,
    server,
    live,
    liveUnknown,
    ranges = ['hour', 'day', 'week'],
    size = 'default',
    columns = 2,
    source,
}: Props) => {
    const [range, setRange] = useState<TimeRange>(ranges[0])

    const held = useHeldValue(live)

    const charts = useServerUsage({
        uuid,
        server,
        live: held,
        liveUnknown,
        range,
        size,
        source,
    })

    return (
        <Card>
            <CardHeader>
                <CardTitle>Usage</CardTitle>
                {/* Proportional digits: the range labels are not counts. */}
                <CardAction className={'normal-nums'}>
                    <SegmentedControl<TimeRange>
                        size={'sm'}
                        value={range}
                        onValueChange={setRange}
                        aria-label={'Range'}
                    >
                        {ranges.map(option => (
                            <SegmentedControlItem key={option} value={option}>
                                {rangeLabels[option]}
                            </SegmentedControlItem>
                        ))}
                    </SegmentedControl>
                </CardAction>
            </CardHeader>
            <CardContent variant={'flush'}>
                <ChartGrid columns={columns}>
                    {charts.map(({ key, ...chart }) => (
                        <MetricChart key={key} {...chart} />
                    ))}
                </ChartGrid>
            </CardContent>
        </Card>
    )
}

export default UsageCard
