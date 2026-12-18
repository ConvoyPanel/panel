import { useIpamSummary } from '@/features/ipam/api.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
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
    const { data: summary } = useIpamSummary()
    const view = summary ? addressCapacity(summary.capacity) : null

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
                    label={'Addresses in use'}
                    value={view?.inUse.toLocaleString()}
                    aside={
                        view?.usable !== null && view?.usable !== undefined
                            ? `of ${view.usable.toLocaleString()}`
                            : undefined
                    }
                    meter={
                        view?.known ? (
                            <SegmentedProgressBar
                                segments={view.segments}
                                aria-label={`${view.percent!.toFixed(0)}% of usable addresses are in use`}
                            />
                        ) : undefined
                    }
                />
                <Tile
                    label={'Free addresses'}
                    value={view?.free.toLocaleString()}
                    aside={
                        view && view.free === 0 && view.ungenerated > 0
                            ? `${view.ungenerated.toLocaleString()} not generated`
                            : undefined
                    }
                />
                <Tile
                    label={'Blocks over 90%'}
                    value={summary?.blocksNearlyFull}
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
                                <bdi>{summary.fullestBlock.label}</bdi> at{' '}
                                {summary.fullestBlock.percent}%
                            </Link>
                        )
                    }
                />
            </CardContent>
        </Card>
    )
}

export default IpamSummaryCards
