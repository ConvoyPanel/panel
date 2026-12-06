import { cn } from '@/utils'
import { TdHTMLAttributes, forwardRef } from 'react'

/**
 * A 48px row: values in ink, 16px between columns, 16px in from the card's
 * edges. Secondary text in a cell sets `text-muted-foreground` itself.
 */
const TableCell = forwardRef<
    HTMLTableCellElement,
    TdHTMLAttributes<HTMLTableCellElement>
>(({ className, ...props }, ref) => (
    <td
        ref={ref}
        data-slot='table-cell'
        className={cn(
            'h-12 px-2 py-2 align-middle first:pl-4 last:pr-4 [&:has([role=checkbox])]:pr-0 [&>[role=checkbox]]:translate-y-[2px]',
            className
        )}
        {...props}
    />
))
TableCell.displayName = 'TableCell'

export default TableCell
