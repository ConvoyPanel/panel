import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { IconChevronRight } from '@tabler/icons-react'
import { forwardRef } from 'react'

import { menuItemClassName } from './menu-classes'

const DropdownMenuSubTrigger = forwardRef<
    HTMLElement,
    MenuPrimitive.SubmenuTrigger.Props & { inset?: boolean }
>(({ className, inset, children, ...props }, ref) => (
    <MenuPrimitive.SubmenuTrigger
        ref={ref}
        data-slot={'dropdown-menu-sub-trigger'}
        data-inset={inset || undefined}
        className={cn(
            menuItemClassName,
            'data-popup-open:bg-foreground/7',
            className
        )}
        {...props}
    >
        {children}
        <IconChevronRight className={'text-faint! -mr-1 ml-auto'} />
    </MenuPrimitive.SubmenuTrigger>
))
DropdownMenuSubTrigger.displayName = 'DropdownMenuSubTrigger'

export default DropdownMenuSubTrigger
