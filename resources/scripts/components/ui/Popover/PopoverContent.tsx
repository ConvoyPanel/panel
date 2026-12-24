import { cn } from '@/utils'
import { Popover as PopoverPrimitive } from '@base-ui/react/popover'
import { forwardRef } from 'react'

import { OverlayPresence } from '@/components/ui/Dialog/held-content.tsx'

/**
 * Glass, like every layer that floats over the page (the Frost board), radius
 * 12 as on the Pickers board. Free content gets a 12px inset; a popover that
 * holds a search list (`Command`, or `PopoverSearch`) drops it so the search
 * row, the list and the footer run edge to edge. See `index.tsx` for that
 * pattern.
 */
const PopoverContent = forwardRef<
    HTMLDivElement,
    PopoverPrimitive.Popup.Props &
        Pick<
            PopoverPrimitive.Positioner.Props,
            'align' | 'alignOffset' | 'anchor' | 'side' | 'sideOffset'
        >
>(
    (
        {
            className,
            children,
            align = 'center',
            alignOffset = 0,
            anchor,
            side = 'bottom',
            sideOffset = 4,
            ...props
        },
        ref
    ) => (
        <PopoverPrimitive.Portal>
            <PopoverPrimitive.Positioner
                align={align}
                alignOffset={alignOffset}
                anchor={anchor}
                side={side}
                sideOffset={sideOffset}
                className={'isolate z-50'}
            >
                <PopoverPrimitive.Popup
                    ref={ref}
                    data-slot={'popover-content'}
                    className={cn(
                        'glass text-popover-foreground rounded-tray z-50 flex max-h-(--available-height) w-72 flex-col gap-3 p-3 text-sm outline-none',
                        'has-[[cmdk-root]]:gap-0 has-[[cmdk-root]]:overflow-hidden has-[[cmdk-root]]:p-0 has-[>[data-slot=popover-search]]:gap-0 has-[>[data-slot=popover-search]]:overflow-hidden has-[>[data-slot=popover-search]]:p-0',
                        'origin-(--transform-origin) transition-[opacity,scale] duration-150 ease-out data-ending-style:duration-100',
                        'data-ending-style:opacity-0 data-starting-style:opacity-0 motion-safe:data-ending-style:scale-[0.97] motion-safe:data-starting-style:scale-[0.97]',
                        className
                    )}
                    {...props}
                >
                    <OverlayPresence />
                    {children}
                </PopoverPrimitive.Popup>
            </PopoverPrimitive.Positioner>
        </PopoverPrimitive.Portal>
    )
)
PopoverContent.displayName = 'PopoverContent'

export default PopoverContent
