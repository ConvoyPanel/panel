import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const AlertTitle = forwardRef<
    HTMLParagraphElement,
    HTMLAttributes<HTMLHeadingElement>
>(({ className, ...props }, ref) => (
    <h5
        ref={ref}
        data-slot={'alert-title'}
        className={cn('col-start-2 mb-0.5 leading-5 font-medium', className)}
        {...props}
    />
))
AlertTitle.displayName = 'AlertTitle'

export default AlertTitle
