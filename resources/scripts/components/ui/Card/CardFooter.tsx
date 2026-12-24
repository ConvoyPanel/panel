import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

import { trayControls } from './tray.ts'

/**
 * The tray's footer, under the card: a status line on the left in 13px muted
 * text, the action on the right as a 28px button.
 *
 * Padding is 8px 8px 4px 16px, with 4px less at the top because the tray's
 * gap makes up the rest. So a button sits 8px below the card, 8px in from the
 * card's right edge (never flush with it) and 8px above the tray's edge. A
 * footer with no button keeps 16px on the right too.
 *
 * Buttons alone in the footer go to the right: the first one takes the slack.
 * After a status line, the part right after it takes the slack instead, so
 * the actions stay together on the right, and when a narrow screen wraps them
 * onto their own line they stay there. Group two or more actions in one
 * element after a status line so they wrap as one.
 * A full-width button (`w-full`) is still allowed, for the auth screens.
 */
const CardFooter = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot='card-footer'
            className={cn(
                'text-hint',
                trayControls,
                'text-muted-foreground flex min-w-0 flex-wrap items-center justify-between gap-2 pt-1 pr-4 pb-1 pl-4 tabular-nums empty:hidden',
                'has-[[data-slot=button]]:pr-2 [&>:first-child:not([data-slot=button])+*]:ml-auto [&>[data-slot=button]:first-child]:ml-auto',
                className
            )}
            {...props}
        />
    )
)
CardFooter.displayName = 'CardFooter'

export default CardFooter
