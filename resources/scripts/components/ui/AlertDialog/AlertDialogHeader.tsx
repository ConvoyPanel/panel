import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const AlertDialogHeader = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'alert-dialog-header'}
        // The question over what it costs, left-aligned at every width.
        className={cn('flex flex-col gap-1', className)}
        {...props}
    />
)
AlertDialogHeader.displayName = 'AlertDialogHeader'

export default AlertDialogHeader
