import {
    addressCapacity,
    addressCapacityMeterLabel,
    addressCapacityReason,
} from '@/features/ipam/capacity.ts'
import {
    AddressStateKind,
    AddressStatePip,
} from '@/features/ipam/components/AddressStateLabel.tsx'
import { AddressCapacity } from '@/types/address-capacity.ts'
import { cn } from '@/utils'
import { i18n } from '@lingui/core'
import { Trans } from '@lingui/react/macro'
import { ReactNode } from 'react'

import { SegmentedProgressBar } from '@/components/ui/Progress'

export interface AddressSpaceTile {
    label: string
    value: ReactNode
    /** Marks the label with the state's key colour, tying the tile to the meter. */
    kind?: AddressStateKind
}

interface Props {
    capacity: AddressCapacity
    tiles: AddressSpaceTile[]
    /** Grid columns from `@3xl` up. Below it, three, or two for four tiles. */
    columns: 4 | 5 | 6
}

const wide: Record<Props['columns'], string> = {
    4: 'grid-cols-2 @3xl:grid-cols-4',
    5: '@3xl:grid-cols-5',
    6: '@3xl:grid-cols-6',
}

/**
 * How full an address space is, the Node board's Allocation card: an "In use"
 * row with the meter under it, then the counts as hairline-divided tiles.
 * Goes straight inside a `CardContent variant='flush'`.
 */
const AddressSpaceSummary = ({ capacity, tiles, columns }: Props) => {
    const view = addressCapacity(capacity)

    return (
        <>
            <div className={'flex flex-col gap-2 px-4 pt-3 pb-3.5'}>
                <span
                    className={
                        'flex items-baseline justify-between gap-3 tabular-nums'
                    }
                >
                    <span className={'text-muted-foreground'}>
                        <Trans>In use</Trans>
                    </span>
                    {view.known ? (
                        <span>
                            <span className={'text-foreground font-medium'}>
                                {i18n.number(view.inUse)}
                            </span>{' '}
                            <span className={'text-hint text-muted-foreground'}>
                                / {i18n.number(view.usable ?? 0)}
                            </span>
                        </span>
                    ) : (
                        <span className={'text-hint text-muted-foreground'}>
                            {view.isSparse
                                ? `${i18n.number(view.inUse)} · ${addressCapacityReason(view)}`
                                : addressCapacityReason(view)}
                        </span>
                    )}
                </span>
                {view.known ? (
                    <SegmentedProgressBar
                        segments={view.segments}
                        aria-label={addressCapacityMeterLabel(view)}
                    />
                ) : (
                    // No ratio, no fill: an empty track would claim "nothing in use".
                    <span
                        aria-hidden
                        className={'bg-segment h-1 rounded-[2px]'}
                    />
                )}
            </div>
            <dl
                className={cn(
                    'grid grid-cols-3 overflow-hidden shadow-[inset_0_1px_0_var(--hairline)]',
                    wide[columns]
                )}
            >
                {tiles.map((tile, index) => (
                    // The hairline is drawn outside each tile, up and to the
                    // left, so the grid's clipping drops it on the outer edges
                    // and only the lines between tiles remain.
                    <div
                        key={index}
                        className={
                            'flex min-w-0 flex-col gap-0.5 px-4 py-3 shadow-[-1px_0_0_var(--hairline),0_-1px_0_var(--hairline)]'
                        }
                    >
                        <dt
                            className={
                                'text-hint text-muted-foreground flex items-center gap-[7px]'
                            }
                        >
                            {tile.kind && <AddressStatePip kind={tile.kind} />}
                            {tile.label}
                        </dt>
                        <dd
                            className={
                                'text-foreground truncate font-medium tabular-nums'
                            }
                        >
                            {tile.value}
                        </dd>
                    </div>
                ))}
            </dl>
        </>
    )
}

export default AddressSpaceSummary
