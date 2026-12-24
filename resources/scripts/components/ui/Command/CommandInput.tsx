import { cn } from '@/utils'
import { IconSearch } from '@tabler/icons-react'
import { Command as CommandPrimitive } from 'cmdk'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    ReactNode,
    forwardRef,
} from 'react'

import { useActiveRowId } from './active-row.ts'

interface CommandInputProps extends ComponentPropsWithoutRef<
    typeof CommandPrimitive.Input
> {
    /** Sits at the right end of the row, such as the command bar's esc key. */
    trailing?: ReactNode
}

/**
 * The 40px search row at the top of a picker or the command bar: a faint
 * glass, no field box, a hairline under it (Pickers and Frost boards). The
 * text is 16px below `md`, like `fieldText`, so iOS does not zoom into the
 * page when it takes focus.
 */
const CommandInput = forwardRef<
    ElementRef<typeof CommandPrimitive.Input>,
    CommandInputProps
>(({ className, trailing, ...props }, ref) => {
    const activeId = useActiveRowId()

    return (
        <div
            data-slot={'command-input-wrapper'}
            className={
                'text-faint after:bg-hairline relative flex h-10 shrink-0 items-center gap-2 px-3 after:absolute after:inset-x-0 after:bottom-0 after:h-px'
            }
        >
            <IconSearch
                aria-hidden
                className={'size-[15px] shrink-0'}
                stroke={2}
            />
            <CommandPrimitive.Input
                ref={ref}
                data-slot={'command-input'}
                className={cn(
                    'text-foreground placeholder:text-faint h-full min-w-0 flex-1 bg-transparent text-base outline-none disabled:cursor-not-allowed disabled:opacity-50 md:text-sm pointer-coarse:text-base',
                    className
                )}
                {...props}
                asChild
            >
                {/* The child's own attributes win over cmdk's. */}
                <input aria-activedescendant={activeId} />
            </CommandPrimitive.Input>
            {trailing}
        </div>
    )
})

CommandInput.displayName = CommandPrimitive.Input.displayName

export default CommandInput
