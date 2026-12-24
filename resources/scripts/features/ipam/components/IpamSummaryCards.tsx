import { useIpamSummary } from '@/features/ipam/api.ts'
import {
    addressCapacity,
    addressCapacityMeterLabel,
} from '@/features/ipam/capacity.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link } from '@tanstack/react-router'
import { ReactNode } from 'react'

import { Card, CardContent } from '@/components/ui/Card'
import { SegmentedProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton.tsx'

/**
 * One figure: the label, the number with a short qualifier after it, and an
 * optional meter on the right, sitting on the figure's baseline (the
 * Dashboard board's metric tiles).
 */
const Tile = ({
    label,
    value,
    aside,
    meter,
}: {
    label: string
    value: ReactNode | undefined
    aside?: ReactNode
    meter?: ReactNode
}) => (
    <div className={'flex min-w-0 items-end justify-between gap-3 px-4 py-3.5'}>
        <div className={'flex min-w-0 flex-col gap-0.5'}>
            <span className={'text-hint text-muted-foreground'}>{label}</span>
            {value === undefined ? (
                <Skeleton className={'my-1 h-6 w-20'} />
            ) : (
                <span className={'flex min-w-0 items-baseline gap-2'}>
                    <span
                        className={'text-heading text-foreground tabular-nums'}
                    >
                        {value}
                    </span>
                    {aside && (
                        <span
                            className={
                                'text-hint text-muted-foreground truncate tabular-nums'
                            }
                        >
                            {aside}
                        </span>
                    )}
                </span>
            )}
        </div>
        {meter && <div className={'mb-2.5 hidden w-24 @lg:block'}>{meter}</div>}
    </div>
)

/**
 * The install's address space at a glance, above the list of block groups:
 * one white card split by hairlines into three tiles.
 */
const IpamSummaryCards = () => {
    const { t, i18n } = useLingui()
    const { data: summary, isError } = useIpamSummary()
    const view = summary ? addressCapacity(summary.capacity) : null
    // The page below says what went wrong and offers to try again.
    const missing = isError ? '—' : undefined
    const usable = i18n.number(view?.usable ?? 0)
    const ungenerated = i18n.number(view?.ungenerated ?? 0)
    const fullestBlock = summary?.fullestBlock?.label
    const fullestPercent = summary?.fullestBlock?.percent

    return (
        <Card>
            <CardContent
                variant={'flush'}
                className={[
                    'grid grid-cols-1 overflow-hidden @2xl:grid-cols-3',
                    // Stacked: a hairline above every tile after the first.
                    // Three across: left of every tile after the first.
                    '@max-2xl:[&>*:nth-child(n+2)]:shadow-[inset_0_1px_0_var(--hairline)]',
                    '@2xl:[&>*:nth-child(n+2)]:shadow-[inset_1px_0_0_var(--hairline)]',
                ].join(' ')}
            >
                <Tile
                    label={t`Addresses in use`}
                    value={view ? i18n.number(view.inUse) : missing}
                    aside={
                        view?.usable !== null && view?.usable !== undefined
                            ? t`of ${usable}`
                            : undefined
                    }
                    meter={
                        view?.known ? (
                            <SegmentedProgressBar
                                segments={view.segments}
                                aria-label={addressCapacityMeterLabel(view)}
                            />
                        ) : undefined
                    }
                />
                <Tile
                    label={t`Free addresses`}
                    value={view ? i18n.number(view.free) : missing}
                    aside={
                        view && view.free === 0 && view.ungenerated > 0
                            ? t`${ungenerated} not generated`
                            : undefined
                    }
                />
                <Tile
                    label={t`Blocks over 90%`}
                    value={summary?.blocksNearlyFull ?? missing}
                    aside={
                        summary?.fullestBlock && (
                            <Link
                                className={
                                    'hover:text-foreground underline-offset-4 hover:underline'
                                }
                                to={
                                    '/admin/ipam/$addressBlockGroupId/blocks/$addressBlockId'
                                }
                                params={{
                                    addressBlockGroupId: String(
                                        summary.fullestBlock.addressBlockGroupId
                                    ),
                                    addressBlockId: String(
                                        summary.fullestBlock.id
                                    ),
                                }}
                            >
                                <Trans>
                                    <bdi>{fullestBlock}</bdi> at{' '}
                                    {fullestPercent}%
                                </Trans>
                            </Link>
                        )
                    }
                />
            </CardContent>
        </Card>
    )
}

export default IpamSummaryCards
