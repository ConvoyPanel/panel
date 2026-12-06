import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { forwardRef, isValidElement } from 'react'

import { menuItemClassName } from './menu-classes'

/**
 * `variant='destructive'` is the red row at the foot of a menu ("Delete
 * server"): red text, a red-tinted highlight. Keep it last, after a separator.
 */
const DropdownMenuItem = forwardRef<
    HTMLElement,
    MenuPrimitive.Item.Props & {
        inset?: boolean
        variant?: 'default' | 'destructive'
        asChild?: boolean
    }
>(
    (
        { className, inset, variant = 'default', asChild, children, ...props },
        ref
    ) => (
        <MenuPrimitive.Item
            ref={ref}
            data-slot={'dropdown-menu-item'}
            data-inset={inset || undefined}
            data-variant={variant}
            render={asChild && isValidElement(children) ? children : undefined}
            className={cn(
                'group/dropdown-menu-item',
                menuItemClassName,
                'data-[variant=destructive]:text-danger-text data-[variant=destructive]:data-highlighted:bg-danger/10 data-[variant=destructive]:[&_svg]:text-danger-text data-[variant=destructive]:data-highlighted:[&_svg]:text-danger-text dark:data-[variant=destructive]:data-highlighted:bg-danger/20',
                className
            )}
            {...props}
        >
            {asChild ? undefined : children}
        </MenuPrimitive.Item>
    )
)
DropdownMenuItem.displayName = 'DropdownMenuItem'

export default DropdownMenuItem
