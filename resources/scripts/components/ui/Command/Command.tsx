import { cn } from '@/utils'
import { Command as CommandPrimitive } from 'cmdk'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

/**
 * No surface of its own: it sits in a glass popover or the command bar and
 * lets that show through.
 */
const Command = forwardRef<
    ElementRef<typeof CommandPrimitive>,
    ComponentPropsWithoutRef<typeof CommandPrimitive>
>(({ className, ...props }, ref) => (
    <CommandPrimitive
        ref={ref}
        data-slot={'command'}
        className={cn(
            'text-popover-foreground flex size-full min-h-0 flex-col overflow-hidden',
            className
        )}
        {...props}
    />
))
Command.displayName = CommandPrimitive.displayName

export default Command
