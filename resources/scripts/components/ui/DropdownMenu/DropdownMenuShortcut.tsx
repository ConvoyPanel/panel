import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const DropdownMenuShortcut = ({
    className,
    ...props
}: HTMLAttributes<HTMLSpanElement>) => {
    return (
        <span
            data-slot={'dropdown-menu-shortcut'}
            className={cn(
                'text-meta text-faint ml-auto pl-4 tabular-nums',
                className
            )}
            {...props}
        />
    )
}
DropdownMenuShortcut.displayName = 'DropdownMenuShortcut'

export default DropdownMenuShortcut
