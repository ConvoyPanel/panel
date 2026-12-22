import { cn } from '@/utils'
import { useLingui } from '@lingui/react/macro'
import { Command as CommandPrimitive } from 'cmdk'
import { ComponentPropsWithoutRef, ElementRef, forwardRef } from 'react'

const CommandList = forwardRef<
    ElementRef<typeof CommandPrimitive.List>,
    ComponentPropsWithoutRef<typeof CommandPrimitive.List>
>(({ className, ...props }, ref) => {
    const { t } = useLingui()

    return (
        <CommandPrimitive.List
            ref={ref}
            data-slot={'command-list'}
            label={t`Suggestions`}
            className={cn(
                'max-h-72 scroll-py-1 overflow-x-hidden overflow-y-auto overscroll-contain p-1 outline-none',
                className
            )}
            {...props}
        />
    )
})

CommandList.displayName = CommandPrimitive.List.displayName

export default CommandList
