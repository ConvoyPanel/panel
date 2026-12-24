import { cn } from '@/utils'

/*
 * Shared by the menu, its submenus and their rows (Frost and Components
 * boards): a glass popup with radius 10 and a 4px inset, 32px rows with a 7px
 * radius (44px under a finger), the ink-at-7% highlight. Opening fades in with a small scale from
 * the side it opened from; closing is quicker. Under reduced motion it only
 * fades.
 */
export const menuPopupClassName = cn(
    'glass text-popover-foreground rounded-menu z-50 flex flex-col p-1 text-sm outline-none',
    'origin-(--transform-origin) transition-[opacity,scale] duration-150 ease-out data-ending-style:duration-100',
    'data-ending-style:opacity-0 data-starting-style:opacity-0 motion-safe:data-ending-style:scale-[0.97] motion-safe:data-starting-style:scale-[0.97]'
)

export const menuItemClassName = cn(
    'text-foreground data-highlighted:bg-foreground/7 relative flex min-h-8 pointer-coarse:min-h-11 shrink-0 cursor-default items-center gap-2 rounded-[7px] px-2.5 py-1.5 text-sm outline-none select-none',
    'data-disabled:pointer-events-none data-disabled:opacity-50 data-[inset=true]:pl-8',
    '[&_svg]:text-muted-foreground data-highlighted:[&_svg]:text-foreground [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*=size-])]:size-4'
)
