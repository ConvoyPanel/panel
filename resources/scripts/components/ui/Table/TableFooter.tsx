import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const TableFooter = forwardRef<
    HTMLTableSectionElement,
    HTMLAttributes<HTMLTableSectionElement>
>(({ className, ...props }, ref) => (
    <tfoot
        ref={ref}
        data-slot='table-footer'
        className={cn(
            'bg-tray border-t font-medium [&>tr]:last:border-b-0',
            className
        )}
        {...props}
    />
))
TableFooter.displayName = 'TableFooter'

export default TableFooter
