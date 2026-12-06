import { cn } from '@/utils'
import { Command as CommandPrimitive } from 'cmdk'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

const CommandEmpty = forwardRef<
    ElementRef<typeof CommandPrimitive.Empty>,
    ComponentPropsWithoutRef<typeof CommandPrimitive.Empty>
>(({ className, ...props }, ref) => (
    <CommandPrimitive.Empty
        ref={ref}
        data-slot={'command-empty'}
        className={cn(
            'text-muted-foreground px-2 py-6 text-center text-sm',
            className
        )}
        {...props}
    />
))

CommandEmpty.displayName = CommandPrimitive.Empty.displayName

export default CommandEmpty
