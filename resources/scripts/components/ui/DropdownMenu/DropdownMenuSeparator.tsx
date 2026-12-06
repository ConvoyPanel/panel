import { cn } from '@/utils'
import { Menu as MenuPrimitive } from '@base-ui/react/menu'
import { forwardRef } from 'react'

// Inset 6px from the popup's padding edge, as on the Frost board.
const DropdownMenuSeparator = forwardRef<
    HTMLDivElement,
    MenuPrimitive.Separator.Props
>(({ className, ...props }, ref) => (
    <MenuPrimitive.Separator
        ref={ref}
        data-slot={'dropdown-menu-separator'}
        className={cn('bg-hairline mx-1.5 my-1 h-px shrink-0', className)}
        {...props}
    />
))
DropdownMenuSeparator.displayName = 'DropdownMenuSeparator'

export default DropdownMenuSeparator
