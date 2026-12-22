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

    const held = useHeldValue(live)
    const liveSamples = useLiveSamples(live, liveUpdatedAt)

    const charts = useServerUsage({
        uuid,
        server,
        live: held,
        liveUnknown,
        liveSamples,
        range,
        size,
        source,
    })

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Usage</Trans>
                </CardTitle>
                {/* Proportional digits: the range labels are not counts. */}
                <CardAction className={'normal-nums'}>
                    <SegmentedControl<UsageRange>
                        size={'sm'}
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
