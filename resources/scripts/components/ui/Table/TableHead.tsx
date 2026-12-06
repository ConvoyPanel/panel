import { cn } from '@/utils'
import { ThHTMLAttributes, forwardRef } from 'react'

/**
 * A column label: 13/20 in the secondary colour, regular weight. The first
 * and last labels meet the card's 16px inset; the rest are 16px apart.
 */
const TableHead = forwardRef<
    HTMLTableCellElement,
    ThHTMLAttributes<HTMLTableCellElement>
>(({ className, ...props }, ref) => (
    <th
        ref={ref}
        data-slot='table-head'
        className={cn(
            'text-hint',
            'text-muted-foreground h-10 px-2 text-left align-middle font-normal whitespace-nowrap first:pl-4 last:pr-4 [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]',
            className
        )}
        {...props}
    />
))
TableHead.displayName = 'TableHead'

export default TableHead
