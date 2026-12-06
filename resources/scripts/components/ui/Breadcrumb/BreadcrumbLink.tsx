import { cn } from '@/utils'
import { Slot } from '@radix-ui/react-slot'
import { ComponentPropsWithoutRef, forwardRef } from 'react'

const BreadcrumbLink = forwardRef<
    HTMLAnchorElement,
    ComponentPropsWithoutRef<'a'> & {
        asChild?: boolean
    }
>(({ asChild, className, ...props }, ref) => {
    const Comp = asChild ? Slot : 'a'

    return (
        <Comp
            ref={ref}
            className={cn(
                'hover:text-foreground focus-visible:shadow-focus rounded-[4px] transition-colors outline-none',
                className
            )}
            {...props}
        />
    )
})
BreadcrumbLink.displayName = 'BreadcrumbLink'

export default BreadcrumbLink
