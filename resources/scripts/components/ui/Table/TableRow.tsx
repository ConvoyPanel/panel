import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const TableRow = forwardRef<
    HTMLTableRowElement,
    HTMLAttributes<HTMLTableRowElement>
>(({ className, ...props }, ref) => (
    <tr
        ref={ref}
        data-slot='table-row'
        className={cn(
            'hover:bg-panel border-b transition-colors data-[state=selected]:bg-[color-mix(in_srgb,var(--focus)_5%,var(--card))]',
            className
        )}
        {...props}
    />
))
TableRow.displayName = 'TableRow'

export default TableRow
