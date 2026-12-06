import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const CommandShortcut = ({
    className,
    ...props
}: HTMLAttributes<HTMLSpanElement>) => {
    return (
        <span
            data-slot={'command-shortcut'}
            className={cn(
                'text-meta text-faint ml-auto pl-4 tabular-nums',
                className
            )}
            {...props}
        />
    )
}
CommandShortcut.displayName = 'CommandShortcut'

export default CommandShortcut
