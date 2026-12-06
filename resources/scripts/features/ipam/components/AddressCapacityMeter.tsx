import {
    addressCapacity,
    addressCapacityReason,
} from '@/features/ipam/capacity.ts'
import { AddressCapacity } from '@/types/address-capacity.ts'
import { cn } from '@/utils'

import { SegmentedProgressBar } from '@/components/ui/Progress'

interface Props {
    capacity: AddressCapacity
    className?: string
}

/**
 * The "In use" cell on the block group, block and node lists: a short meter
 * and "108 of 253", the shape of the Nodes list's memory column.
 *
 * A sparse block and a block with nothing generated have no ratio. Both say
 * so in the same place and weight instead of drawing a bar pinned at zero,
 * which would read as "empty".
 */
const AddressCapacityMeter = ({ capacity, className }: Props) => {
    const view = addressCapacity(capacity)

    if (!view.known) {
        return (
            <span
                className={cn(
                    'text-hint text-muted-foreground whitespace-nowrap',
                    className
                )}
            >
                {view.isSparse
                    ? `${view.inUse.toLocaleString()} in use · ${addressCapacityReason(view)}`
                    : addressCapacityReason(view)}
            </span>
        )
    }

    return (
        <span className={cn('flex items-center gap-2.5', className)}>
            <SegmentedProgressBar
                segments={view.segments}
                className={'w-16 shrink-0'}
                aria-label={`${view.percent!.toFixed(0)}% of usable addresses are in use`}
            />
            <span
                className={
                    'text-hint text-muted-foreground whitespace-nowrap tabular-nums'
                }
            >
                <span className={'text-foreground'}>
                    {view.inUse.toLocaleString()}
                </span>{' '}
                of {(view.usable ?? 0).toLocaleString()}
            </span>
        </span>
    )
}

export default AddressCapacityMeter
