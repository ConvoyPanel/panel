import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const AlertDialogFooter = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'alert-dialog-footer'}
        // DialogFooter's row: Cancel, then the confirming action.
        className={cn(
            'flex flex-wrap items-center justify-end gap-2 pt-1',
            className
        )}
        {...props}
    />
)
AlertDialogFooter.displayName = 'AlertDialogFooter'

export default AlertDialogFooter
