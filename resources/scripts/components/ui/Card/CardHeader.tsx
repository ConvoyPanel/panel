import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * The title row of a tray: `CardTitle` on the left, an optional
 * `CardDescription` under it, an optional `CardAction` on the right.
 *
 * Padding is 8px 16px with 4px less at the bottom, because the tray's 4px gap
 * makes up the rest: the title sits 12px below the tray's edge and 8px above
 * the card, a 36px row. A `CardAction` is centered on the title's line and
 * does not make the row taller.
 *
 * A tray gets a title row or a column-label row, never both. A titled tray
 * that holds a table passes `title` to `CardTable` instead, which puts it in
 * the first column's place.
 */
const CardHeader = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot='card-header'
            className={cn(
                'grid min-w-0 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 px-4 pt-2 pb-1',
                // A 32px segmented control sits 4px inside the tray's top edge
                // and its card (Main board, Usage); the title stays centered on
                // it, 2px higher than in a plain title row.
                'has-[[data-slot=segmented-control]]:py-1.5',
                className
            )}
            {...props}
        />
    )
)
CardHeader.displayName = 'CardHeader'

export default CardHeader
