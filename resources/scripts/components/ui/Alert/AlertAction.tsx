import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * The notice's one action, on the right and centered on the text block: a
 * `size='sm'` outline or ghost button, or a link. On a phone it goes under the
 * text, which would otherwise wrap into a narrow column beside it.
 */
const AlertAction = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot={'alert-action'}
            className={cn(
                'col-start-2 mt-2 flex flex-wrap items-center gap-2 empty:hidden sm:col-start-3 sm:row-span-2 sm:row-start-1 sm:-my-1 sm:self-center',
                className
            )}
            {...props}
        />
    )
)
AlertAction.displayName = 'AlertAction'

export default AlertAction
