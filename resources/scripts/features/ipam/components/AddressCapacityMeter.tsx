import {
    addressCapacity,
    addressCapacityMeterLabel,
    addressCapacityReason,
} from '@/features/ipam/capacity.ts'
import { AddressCapacity } from '@/types/address-capacity.ts'
import { cn } from '@/utils'
import { i18n } from '@lingui/core'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'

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
    const inUse = i18n.number(view.inUse)
    const usable = i18n.number(view.usable ?? 0)

    if (!view.known) {
        return (
            <span
                className={cn(
                    'text-hint text-muted-foreground whitespace-nowrap',
                    className
                )}
            >
                {view.isSparse
                    ? [t`${inUse} in use`, addressCapacityReason(view)].join(
                          ' · '
                      )
                    : addressCapacityReason(view)}
            </span>
        )
    }

    return (
        <span className={cn('flex items-center gap-2.5', className)}>
            <SegmentedProgressBar
                segments={view.segments}
                className={'w-16 shrink-0'}
                aria-label={addressCapacityMeterLabel(view)}
            />
            <span
                className={
                    'text-hint text-muted-foreground whitespace-nowrap tabular-nums'
                }
            >
                <Trans>
                    <span className={'text-foreground'}>{inUse}</span> of{' '}
                    {usable}
                </Trans>
            </span>
        </span>
    )
}

export default AddressCapacityMeter
