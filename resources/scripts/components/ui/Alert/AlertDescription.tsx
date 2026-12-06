import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const AlertDescription = forwardRef<
    HTMLParagraphElement,
    HTMLAttributes<HTMLParagraphElement>
>(({ className, ...props }, ref) => (
    <div
        ref={ref}
        data-slot={'alert-description'}
        className={cn('col-start-2 text-sm [&_p+p]:mt-1', className)}
        {...props}
    />
))
AlertDescription.displayName = 'AlertDescription'

export default AlertDescription
