import {
    type LiveUsage,
    type UsageRange,
    type UsageSource,
    rangeLabels,
    useHeldValue,
    useLiveSamples,
    useServerUsage,
} from '@/features/servers/components/client/Overview/usage.ts'
import type { TimeRange } from '@/features/servers/detail/api.ts'
import type { Server } from '@/types/server'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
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
    /** When `live` was read, so each poll is one sample even if unchanged. */
    liveUpdatedAt: number
    liveUnknown: boolean
    /**
     * The history ranges offered, shortest first; the first is the default.
     * Live always comes before them.
     */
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
    liveUpdatedAt,
    liveUnknown,
    ranges = ['hour', 'day', 'week'],
    size = 'default',
    columns = 2,
    source,
}: Props) => {
    const { t, i18n } = useLingui()
    const [range, setRange] = useState<UsageRange>(ranges[0])
    const manyRanges = ranges.length > 3

    const held = useHeldValue(live)
    const liveSamples = useLiveSamples(live, liveUpdatedAt)

    const charts = useServerUsage({
        uuid,
        server,
        live: liveUnknown ? undefined : held,
        liveUnknown,
        liveSamples,
        range,
        size,
        source,
    })

    return (
        <Card>
            <CardHeader className={cn(manyRanges && '@max-md:gap-y-2')}>
                <CardTitle>
                    <Trans>Usage</Trans>
                </CardTitle>
                {/* Proportional digits: the range labels are not counts. */}
                <CardAction
                    className={cn(
                        'normal-nums',
                        // On a phone the full set of ranges doesn't fit
                        // beside the title, so it gets the line below.
                        manyRanges &&
                            '@max-md:col-span-2 @max-md:col-start-1 @max-md:row-span-1 @max-md:row-start-2 @max-md:mx-[-12px]! @max-md:my-0 @max-md:justify-self-stretch'
                    )}
                >
                    <SegmentedControl<UsageRange>
                        size={'sm'}
                        className={cn(
                            manyRanges &&
                                '@max-md:w-full @max-md:[&>button]:grow @max-md:[&>button]:px-1'
                        )}
                        value={range}
                        onValueChange={setRange}
                        aria-label={t`Range`}
                    >
                        {(['live', ...ranges] as UsageRange[]).map(option => (
                            <SegmentedControlItem key={option} value={option}>
                                {i18n._(rangeLabels[option])}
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
