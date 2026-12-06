import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const TableCaption = forwardRef<
    HTMLTableCaptionElement,
    HTMLAttributes<HTMLTableCaptionElement>
>(({ className, ...props }, ref) => (
    <caption
        ref={ref}
        className={cn('text-muted-foreground mt-4 text-sm', className)}
        {...props}
    />
))
TableCaption.displayName = 'TableCaption'

export default TableCaption
