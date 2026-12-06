import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { IconCheck } from '@tabler/icons-react'
import { forwardRef } from 'react'

import { menuItemClassName } from './menu-classes'

const DropdownMenuRadioItem = forwardRef<
    HTMLElement,
    MenuPrimitive.RadioItem.Props & { inset?: boolean }
>(({ className, children, inset, ...props }, ref) => (
    <MenuPrimitive.RadioItem
        ref={ref}
        data-slot={'dropdown-menu-radio-item'}
        data-inset={inset || undefined}
        className={cn(menuItemClassName, 'pr-8', className)}
        {...props}
    >
        <span
            data-slot={'dropdown-menu-radio-item-indicator'}
            className={
                '[&_svg]:text-foreground! pointer-events-none absolute right-2.5 flex items-center justify-center'
            }
        >
            <MenuPrimitive.RadioItemIndicator>
                <IconCheck />
            </MenuPrimitive.RadioItemIndicator>
        </span>
        {children}
    </MenuPrimitive.RadioItem>
))
DropdownMenuRadioItem.displayName = 'DropdownMenuRadioItem'

export default DropdownMenuRadioItem
