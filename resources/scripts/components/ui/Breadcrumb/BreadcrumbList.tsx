import { cn } from '@/utils'
import { ComponentPropsWithoutRef, forwardRef } from 'react'

const BreadcrumbList = forwardRef<
    HTMLOListElement,
    ComponentPropsWithoutRef<'ol'>
>(({ className, ...props }, ref) => (
    <ol
        ref={ref}
        className={cn(
            'text-muted-foreground flex flex-wrap items-center gap-2 text-sm break-words',
            className
        )}
        {...props}
    />
))
BreadcrumbList.displayName = 'BreadcrumbList'

export default BreadcrumbList
