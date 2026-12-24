import type { UserResources } from '@/types/admin/user.ts'
import { formatNumber } from '@/utils/format.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import byteSize from 'byte-size'
import { ReactNode } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import LinearProgressBar from '@/components/ui/Progress/LinearProgressBar.tsx'
import Skeleton from '@/components/ui/Skeleton.tsx'

interface Props {
    resources: UserResources | undefined
}

const sizeParts = (bytes: number) => {
    const { value, unit } = byteSize(bytes, { units: 'iec', precision: 1 })

    return { value, unit }
}

const formatBytes = (bytes: number) => {
    const { value, unit } = sizeParts(bytes)

    return `${value} ${unit}`
}

/*
 * Hairlines between the cells of a two-column grid of figures: left of the
 * right-hand cells, above the second row. The same rules as the node
 * overview's live figures.
 */
const quadrantRules = [
    '[&>*:nth-child(2)]:shadow-[inset_1px_0_0_var(--hairline)]',
    '[&>*:nth-child(3)]:shadow-[inset_0_1px_0_var(--hairline)]',
    '[&>*:nth-child(4)]:shadow-[inset_1px_0_0_var(--hairline),inset_0_1px_0_var(--hairline)]',
].join(' ')

/**
 * One figure (Node board, Live resources): a 13px label, the value at the
 * figure size with its unit set small after it, the total after that, and a
 * meter under it when the value is a share of something.
 */
const Figure = ({
    label,
    value,
    unit,
    of,
    meter,
}: {
    label: string
    value: ReactNode
    unit?: string
    of?: string
    meter?: ReactNode
}) => (
    <div className={'flex min-w-0 flex-col gap-2 px-4 pt-3 pb-3.5'}>
        <span className={'text-hint text-muted-foreground'}>{label}</span>
        <span className={'text-figure text-foreground tabular-nums'}>
            {value}
            {unit && (
                <span
                    className={
                        'text-hint text-muted-foreground ml-[3px] font-normal tracking-normal'
                    }
                >
                    {unit}
                </span>
            )}
            {/* The space lets a long one go to the next line on a phone. */}
            {of && ' '}
            {of && (
                <span
                    className={
                        'text-hint text-muted-foreground ml-0.5 font-normal tracking-normal whitespace-nowrap'
                    }
                >
                    {of}
                </span>
            )}
        </span>
        {meter}
    </div>
)

/**
 * What one account holds across the fleet, as one tray of four figures.
 *
 * Allocation, not consumption: these are the limits written on the account's
 * servers, which is the figure an operator sizing a node or reading a support
 * ticket is after. Live usage belongs to a server, on that server's own page.
 * The server count and its conditions are on the Servers tray beside this.
 */
const UserResourceCards = ({ resources }: Props) => {
    const { t } = useLingui()
    if (!resources) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Allocation</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <Skeleton className={'h-32 w-full'} />
                </CardContent>
            </Card>
        )
    }

    const { nodesCount } = resources
    const memory = sizeParts(resources.memory)
    const disk = sizeParts(resources.disk)
    const bandwidth = sizeParts(resources.bandwidthUsage)

    // A server with no limit makes the summed allowance unlimited too, so the
    // total reads Unmetered and there is no ratio to draw. A total of 0 with
    // servers is all quotas of nothing, which are throttled, so it reads full.
    const limit = resources.bandwidthLimit
    const usedPercent =
        limit === null
            ? 0
            : limit > 0
              ? Math.min((resources.bandwidthUsage / limit) * 100, 100)
              : resources.serversCount > 0
                ? 100
                : 0
    const percent = formatNumber(usedPercent, 0)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Allocation</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent
                variant={'flush'}
                className={`grid grid-cols-2 overflow-hidden ${quadrantRules}`}
            >
                <Figure
                    label={'vCPU'}
                    value={resources.cpu}
                    of={
                        nodesCount > 0
                            ? plural(nodesCount, {
                                  one: 'on # node',
                                  other: 'on # nodes',
                              })
                            : undefined
                    }
                />
                <Figure
                    label={t`Memory`}
                    value={memory.value}
                    unit={memory.unit}
                />
                <Figure label={t`Disk`} value={disk.value} unit={disk.unit} />
                <Figure
                    label={t`Bandwidth this period`}
                    value={bandwidth.value}
                    unit={bandwidth.unit}
                    of={
                        limit === null
                            ? t`Unmetered`
                            : `/ ${formatBytes(limit)}`
                    }
                    meter={
                        limit !== null && (
                            <LinearProgressBar
                                value={usedPercent}
                                aria-label={t`${percent}% of the bandwidth allowance used`}
                                indicatorClassName={'bg-chart-bandwidth'}
                            />
                        )
                    }
                />
            </CardContent>
        </Card>
    )
}

export default UserResourceCards
