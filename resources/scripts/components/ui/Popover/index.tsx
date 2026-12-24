import { Popover as PopoverPrimitive } from '@base-ui/react/popover'
import { forwardRef, isValidElement } from 'react'

import {
    RootOpenProvider,
    useCloseOnBack,
    useTrackedOpen,
} from '@/components/ui/Dialog/held-content.tsx'

import PopoverContent from './PopoverContent'
import {
    PopoverBody,
    PopoverFooter,
    PopoverSearch,
    popoverItemClassName,
} from './PopoverParts'

const Popover = ({ onOpenChange, ...props }: PopoverPrimitive.Root.Props) => {
    const [open, track] = useTrackedOpen(props, onOpenChange)
    const actionsRef = useCloseOnBack(open, props.actionsRef)

    return (
        <RootOpenProvider value={open}>
            <PopoverPrimitive.Root
                {...props}
                actionsRef={actionsRef}
                onOpenChange={track}
            />
        </RootOpenProvider>
    )
}

/*
 * A picker (Pickers board) is a glass popover with a search row, a scrolling
 * list and an optional footer. With cmdk doing the filtering and the keyboard:
 *
 *   <PopoverContent className='w-(--anchor-width)' align='start'>
 *       <Command>
 *           <CommandInput placeholder='Search presets' />
 *           <CommandList className='h-[260px] max-h-none'>
 *               <CommandItem>…</CommandItem>
 *           </CommandList>
 *           <PopoverFooter>12 presets <Button variant='ghost' size='sm'>Manage presets</Button></PopoverFooter>
 *       </Command>
 *   </PopoverContent>
 *
 * Without it (two panes over one search, as the image picker does), use
 * `PopoverSearch` and one `PopoverBody` per pane, with `popoverItemClassName`
 * on the rows. Either way the popover drops its own padding for them.
 */

/**
 * Compatibility wrapper for the existing Radix-style `asChild` call sites.
 */
const PopoverTrigger = forwardRef<
    HTMLButtonElement,
    PopoverPrimitive.Trigger.Props & { asChild?: boolean }
>(({ asChild, children, ...props }, ref) => (
    <PopoverPrimitive.Trigger
        ref={ref}
        data-slot={'popover-trigger'}
        render={asChild && isValidElement(children) ? children : undefined}
        {...props}
    >
        {asChild ? undefined : children}
    </PopoverPrimitive.Trigger>
))
PopoverTrigger.displayName = 'PopoverTrigger'

export {
    Popover,
    PopoverTrigger,
    PopoverContent,
    PopoverSearch,
    PopoverBody,
    PopoverFooter,
    popoverItemClassName,
}
