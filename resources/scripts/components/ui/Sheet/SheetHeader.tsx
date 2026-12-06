import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

// Right padding keeps a long title clear of the close button.
const SheetHeader = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'sheet-header'}
        className={cn('flex flex-col gap-1 pr-8 text-left', className)}
        {...props}
    />
)
SheetHeader.displayName = 'SheetHeader'

export default SheetHeader
