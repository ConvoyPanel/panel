import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const DialogHeader = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'dialog-header'}
        // Title over its description, left-aligned at every width. The right
        // padding keeps a long title clear of the corner close button.
        className={cn('flex flex-col gap-1 pr-8', className)}
        {...props}
    />
)
DialogHeader.displayName = 'DialogHeader'

export default DialogHeader
