import { cn } from '@/utils'
import * as TooltipPrimitive from '@radix-ui/react-tooltip'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

/**
 * A small ink chip (Components board): 26px tall, 12px medium white text, no
 * shadow. It fades in; the slight zoom is skipped under reduced motion.
 */
const TooltipContent = forwardRef<
    ElementRef<typeof TooltipPrimitive.Content>,
    ComponentPropsWithoutRef<typeof TooltipPrimitive.Content>
>(({ className, sideOffset = 6, ...props }, ref) => (
    <TooltipPrimitive.Portal>
        <TooltipPrimitive.Content
            ref={ref}
            sideOffset={sideOffset}
            className={cn(
                'bg-primary text-meta text-primary-foreground z-50 max-w-72 origin-(--radix-tooltip-content-transform-origin) overflow-hidden rounded-[7px] px-2 py-[5px] font-medium',
                'animate-in fade-in-0 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 motion-safe:zoom-in-95 motion-safe:data-[state=closed]:zoom-out-95 duration-100',
                className
            )}
            {...props}
        />
    </TooltipPrimitive.Portal>
))
TooltipContent.displayName = TooltipPrimitive.Content.displayName

export default TooltipContent
