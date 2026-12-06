import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

const SheetFooter = ({
    className,
    ...props
}: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot={'sheet-footer'}
        className={cn(
            'flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end',
            className
        )}
        {...props}
    />
)
SheetFooter.displayName = 'SheetFooter'

export default SheetFooter
