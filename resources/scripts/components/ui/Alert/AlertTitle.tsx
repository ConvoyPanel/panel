import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const AlertTitle = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        // Not a heading: a notice turns up anywhere, and an `h5` there breaks the
        // page's outline.
        <div
            ref={ref}
            data-slot={'alert-title'}
            className={cn(
                'col-start-2 mb-0.5 leading-5 font-medium',
                className
            )}
            {...props}
        />
    )
)
AlertTitle.displayName = 'AlertTitle'

export default AlertTitle
