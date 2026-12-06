import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { IconCheck } from '@tabler/icons-react'
import { forwardRef } from 'react'

import { menuItemClassName } from './menu-classes'

const DropdownMenuCheckboxItem = forwardRef<
    HTMLElement,
    MenuPrimitive.CheckboxItem.Props & { inset?: boolean }
>(({ className, children, checked, inset, ...props }, ref) => (
    <MenuPrimitive.CheckboxItem
        ref={ref}
        data-slot={'dropdown-menu-checkbox-item'}
        data-inset={inset || undefined}
        className={cn(menuItemClassName, 'pr-8', className)}
        checked={checked}
        {...props}
    >
        <span
            data-slot={'dropdown-menu-checkbox-item-indicator'}
            className={
                '[&_svg]:text-foreground! pointer-events-none absolute right-2.5 flex items-center justify-center'
            }
        >
            <MenuPrimitive.CheckboxItemIndicator>
                <IconCheck />
            </MenuPrimitive.CheckboxItemIndicator>
        </span>
        {children}
    </MenuPrimitive.CheckboxItem>
))
DropdownMenuCheckboxItem.displayName = 'DropdownMenuCheckboxItem'

export default DropdownMenuCheckboxItem
