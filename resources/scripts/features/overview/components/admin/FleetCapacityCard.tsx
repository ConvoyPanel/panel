import type { AdminPermission } from '@/features/roles/types.ts'
import { plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import type { LinkProps } from '@tanstack/react-router'
import { ReactNode } from 'react'

import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { LinearProgressBar } from '@/components/ui/Progress'

import OverviewLink from './OverviewLink'
import { bytes, meterFill, num } from './overview-helpers'

type OverviewData = App.Data.Admin.Overview.OverviewData

/** The part of a row's figures that is in use. */
const Used = ({ children }: { children?: ReactNode }) => (
    <span className={'text-foreground font-medium'}>{children}</span>
)

/** What the used part is measured against. */
const Rest = ({ children }: { children?: ReactNode }) => (
    <span className={'text-hint text-muted-foreground'}>{children}</span>
)

/**
 * One resource: the label on the left, the figures on the right, a meter in
 * the series color under them (red once it runs hot), and an optional line
 * of detail under the meter. A resource with nothing to measure against
 * shows "None" and no meter: an empty bar would claim "nothing in use".
 */
const CapacityRow = ({
    label,
    figures,
    percent,
    series,
    detail,
    link,
    permission,
}: {
    label: string
    /** Omitted when there is no total to measure against. */
    figures?: ReactNode
    percent: number
    series: string
    detail?: ReactNode
    link: LinkProps
    permission: AdminPermission
}) => (
    <div
        className={
            'relative flex flex-col justify-center gap-2 px-4 pt-3 pb-3.5'
        }
    >
        <div className={'flex items-baseline justify-between gap-3'}>
            <OverviewLink
                link={link}
                permission={permission}
                className={'text-muted-foreground'}
            >
                {label}
            </OverviewLink>
            {figures === undefined ? (
                <span className={'text-muted-foreground'}>
                    <Trans>None</Trans>
                </span>
            ) : (
                <span className={'text-right tabular-nums'}>{figures}</span>
            )}
        </div>
        {figures !== undefined && (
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
    const { t } = useLingui()
    const { memory, storage, addresses } = data
    const memoryAllocated = bytes(memory.allocated)
    const memoryTotal = bytes(memory.total)
    const storageAllocated = bytes(storage.allocated)
    const storageTotal = bytes(storage.total)
    const { pools } = addresses
    const assigned = num(addresses.assigned)
    const total = num(addresses.total)
    const available = num(addresses.available)

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Fleet capacity</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'rows'}>
                <CapacityRow
                    label={t`Memory allocated`}
                    link={{ to: '/admin/nodes' }}
                    permission={'nodes.read'}
                    series={'bg-chart-memory'}
                    figures={
                        memory.total > 0 ? (
                            <Trans>
                                <Used>{memoryAllocated}</Used>{' '}
                                <Rest>of {memoryTotal}</Rest>
                            </Trans>
                        ) : undefined
                    }
                    percent={memory.percent}
                />
                <CapacityRow
                    label={t`Storage allocated`}
                    link={{ to: '/admin/storage' }}
                    permission={'nodes.read'}
                    series={'bg-chart-disk'}
                    figures={
                        storage.total > 0 ? (
                            <Trans>
                                <Used>{storageAllocated}</Used>{' '}
                                <Rest>of {storageTotal}</Rest>
                            </Trans>
                        ) : undefined
                    }
                    percent={storage.percent}
                />
                <CapacityRow
                    label={t`IP addresses`}
                    link={{ to: '/admin/ipam' }}
                    permission={'address-block-groups.read'}
                    series={'bg-chart-cpu'}
                    figures={
                        addresses.total > 0 ? (
                            <Trans>
                                <Used>
                                    {assigned} / {total}
                                </Used>{' '}
                                <Rest>assigned</Rest>
                            </Trans>
                        ) : undefined
                    }
                    percent={addresses.percent}
                    detail={
                        addresses.total > 0 &&
                        [
                            plural(pools, {
                                one: '# pool',
                                other: '# pools',
                            }),
                            t`${available} available`,
                        ].join(' · ')
                    }
                />
            </CardContent>
        </Card>
    )
}

export default FleetCapacityCard
