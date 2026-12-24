import { cn } from '@/utils'
import { Command as CommandPrimitive } from 'cmdk'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

/**
 * A 32px row, 44px under a finger, with the same 8px radius and highlight as a menu item, so a
 * picker and a menu read as the same kind of list.
 */
const CommandItem = forwardRef<
    ElementRef<typeof CommandPrimitive.Item>,
    ComponentPropsWithoutRef<typeof CommandPrimitive.Item>
>(({ className, ...props }, ref) => (
    <CommandPrimitive.Item
        ref={ref}
        data-slot={'command-item'}
        className={cn(
            'group/command-item text-foreground data-[selected=true]:bg-foreground/7 rounded-control relative flex min-h-8 cursor-default items-center gap-2.5 px-2 py-1.5 text-sm outline-none select-none data-[disabled=true]:pointer-events-none data-[disabled=true]:opacity-50 pointer-coarse:min-h-11',
            '[&_svg]:pointer-events-none [&>svg]:size-4 [&>svg]:shrink-0',
            className
        )}
        {...props}
    />
))

CommandItem.displayName = CommandPrimitive.Item.displayName

export default CommandItem
