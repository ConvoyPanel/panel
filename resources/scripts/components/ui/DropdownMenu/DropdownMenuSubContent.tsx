import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { forwardRef } from 'react'

import { menuPopupClassName } from './menu-classes'

const DropdownMenuSubContent = forwardRef<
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
            alignOffset = -4,
            side = 'right',
            sideOffset = 2,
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
                    data-slot={'dropdown-menu-sub-content'}
                    className={cn(
                        menuPopupClassName,
                        'max-h-(--available-height) w-auto min-w-36 overflow-x-hidden overflow-y-auto',
                        className
                    )}
                    {...props}
                />
            </MenuPrimitive.Positioner>
        </MenuPrimitive.Portal>
    )
)
DropdownMenuSubContent.displayName = 'DropdownMenuSubContent'

export default DropdownMenuSubContent
