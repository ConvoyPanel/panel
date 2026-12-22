import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * The notice's one action, on the right and centered on the text block: a
 * `size='sm'` outline or ghost button, or a link.
 */
const AlertAction = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot={'alert-action'}
            className={cn(
                'col-start-3 row-span-2 row-start-1 -my-1 flex items-center gap-2 self-center',
                className
            )}
            {...props}
        />
    )
)
AlertAction.displayName = 'AlertAction'

export default AlertAction
