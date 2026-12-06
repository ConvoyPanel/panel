import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { forwardRef } from 'react'

import { menuPopupClassName } from './menu-classes'

const DropdownMenuContent = forwardRef<
    HTMLDivElement,
    MenuPrimitive.Popup.Props &
        Pick<
            MenuPrimitive.Positioner.Props,
            'align' | 'alignOffset' | 'side' | 'sideOffset'
        >
>(
    (
        {
            align = 'start',
            alignOffset = 0,
            side = 'bottom',
            sideOffset = 4,
            className,
            ...props
        },
        ref
    ) => (
        <MenuPrimitive.Portal>
            <MenuPrimitive.Positioner
                className={'isolate z-50 outline-none'}
                align={align}
                alignOffset={alignOffset}
                side={side}
                sideOffset={sideOffset}
            >
                <MenuPrimitive.Popup
                    ref={ref}
                    data-slot={'dropdown-menu-content'}
                    className={cn(
                        menuPopupClassName,
                        // The trigger's width is a floor, not the width. Pinning
                        // the menu to `w-[--anchor-width]` is Select behaviour --
                        // there the popup stands in for the trigger, so matching
                        // it is the point -- and applied to a menu it wraps the
                        // items' own labels under a small button. 176px is the
                        // row menu on the Frost board. Capped at the space the
                        // positioner reports so a long label cannot push the
                        // menu off-screen instead.
                        'max-h-(--available-height) max-w-(--available-width) min-w-[max(11rem,var(--anchor-width))] overflow-x-hidden overflow-y-auto data-closed:overflow-hidden',
                        className
                    )}
                    {...props}
                />
            </MenuPrimitive.Positioner>
        </MenuPrimitive.Portal>
    )
)
DropdownMenuContent.displayName = 'DropdownMenuContent'

export default DropdownMenuContent
