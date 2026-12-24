import type { AdminPermission } from '@/features/roles/types.ts'
import { useLingui } from '@lingui/react/macro'
import { IconChevronDown, IconChevronUp } from '@tabler/icons-react'
import type { LinkProps } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'

import OverviewLink from './OverviewLink'
import Sparkline from './Sparkline'
import { num } from './overview-helpers'

type MetricTrend = App.Data.Admin.Overview.MetricTrendData

/**
 * Change since last week, with a small chevron (Dashboard board). Shown only
 * when the API has history to compare against (`delta` is null on a fresh
 * install) and something changed: a 0 beside the count says nothing.
 */
const Delta = ({ delta }: { delta: number | null }) => {
    const { t } = useLingui()
    if (delta === null) return null

    const rounded = Math.round(delta)
    if (rounded === 0) return null

    const Chevron = rounded > 0 ? IconChevronUp : IconChevronDown

    return (
        <span
            title={t`Change since last week`}
            className={
                'text-hint text-muted-foreground inline-flex items-center gap-0.5 tabular-nums'
            }
        >
            <Chevron aria-hidden className={'size-3'} stroke={2.4} />
            <span className={'sr-only'}>{rounded > 0 ? t`Up` : t`Down`}</span>
            {num(Math.abs(rounded))}
        </span>
    )
}

/**
 * One count: the label, the figure with its weekly change, and a sparkline of
 * the last 30 days on the right, sitting on the figure's baseline.
 */
const MetricTile = ({
    label,
    value,
    trend,
    link,
    permission,
}: {
    label: string
    value: number
    trend: MetricTrend
    /** The list the figure counts. */
    link: LinkProps
    permission: AdminPermission
}) => (
    <div
        className={
            'relative flex min-w-0 items-end justify-between gap-3 px-4 py-3.5'
        }
    >
        <div className={'flex min-w-0 flex-col gap-0.5'}>
            <OverviewLink
                link={link}
                permission={permission}
                className={'text-hint text-muted-foreground'}
            >
                {label}
            </OverviewLink>
            <span className={'flex items-baseline gap-2'}>
                <span className={'text-heading text-foreground tabular-nums'}>
                    {num(value)}
                </span>
                <Delta delta={trend.delta} />
            </span>
        </div>
        {/* Below @lg two tiles share a phone's width, and the line no longer
            fits beside the figure. */}
        <Sparkline series={trend.series} className={'hidden @lg:block'} />
    </div>
)

/**
 * The fleet's four counts as one white card split by hairlines, four across
 * and two by two when the column is narrow.
 */
const MetricTiles = ({
    data,
}: {
    data: App.Data.Admin.Overview.OverviewData
}) => {
    const { t } = useLingui()

    return (
        <Card>
            <CardContent
                variant={'flush'}
                className={[
                    'grid grid-cols-2 overflow-hidden @4xl:grid-cols-4',
                    // Two by two: a hairline left of the right-hand tiles and
                    // above the second row. Four across: left of every tile
                    // after the first.
                    '@max-4xl:[&>*:nth-child(2)]:shadow-[inset_1px_0_0_var(--hairline)]',
                    '@max-4xl:[&>*:nth-child(3)]:shadow-[inset_0_1px_0_var(--hairline)]',
                    '@max-4xl:[&>*:nth-child(4)]:shadow-[inset_1px_0_0_var(--hairline),inset_0_1px_0_var(--hairline)]',
                    '@4xl:[&>*:nth-child(n+2)]:shadow-[inset_1px_0_0_var(--hairline)]',
                ].join(' ')}
            >
                <MetricTile
                    label={t`Servers`}
                    value={data.summary.servers}
                    trend={data.trends.servers}
                    link={{ to: '/admin/servers' }}
                    permission={'servers.read'}
                />
                <MetricTile
                    label={t`Nodes`}
                    value={data.summary.nodes}
                    trend={data.trends.nodes}
                    link={{ to: '/admin/nodes' }}
                    permission={'nodes.read'}
                />
                <MetricTile
                    label={t`Users`}
                    value={data.summary.users}
                    trend={data.trends.users}
                    link={{ to: '/admin/users' }}
                    permission={'users.read'}
                />
                <MetricTile
                    label={t`Backups`}
                    value={data.backups.total}
                    trend={data.trends.backups}
                    link={{ to: '/admin/policies/backups' }}
                    permission={'servers.read'}
                />
            </CardContent>
        </Card>
    )
}

export default MetricTiles
