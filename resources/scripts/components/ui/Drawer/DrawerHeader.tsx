import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const DrawerHeader = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'drawer-header'}
        // The DialogHeader stack: title over description, left-aligned.
        className={cn(
            'short:py-2 flex shrink-0 flex-col gap-1 p-4 text-left',
            className
        )}
        {...props}
    />
)
DrawerHeader.displayName = 'DrawerHeader'

export default DrawerHeader
