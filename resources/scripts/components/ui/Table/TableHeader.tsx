import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

const TableHeader = forwardRef<
    HTMLTableSectionElement,
    HTMLAttributes<HTMLTableSectionElement>
>(({ className, ...props }, ref) => (
    <thead
        ref={ref}
        data-slot='table-header'
        className={cn('[&_tr]:border-b [&_tr]:hover:bg-transparent', className)}
        {...props}
    />
))
TableHeader.displayName = 'TableHeader'

export default TableHeader
