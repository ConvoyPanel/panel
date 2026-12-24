import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * The tray: a recessed gray surface that holds a title row (`CardHeader`) or a
 * column-label row (`CardTable`), one or more white cards (`CardContent`) and
 * an optional footer (`CardFooter`). See docs/card-design.md.
 *
 * The 4px padding and the 4px gap are the tray's; everything inside measures
 * from them. `CardHeader` and `CardFooter` take 4px less on the side that
 * faces a card, so a title still sits 8px above its card and a footer button
 * 8px below it, as on the boards.
 *
 * `flex-col` is what makes cards in a row share one height: a grid row
 * stretches every tray to the tallest, and `CardContent` (`flex-1`) takes the
 * extra height instead of leaving it dead under the card.
 *
 * A `<form noValidate >` straight inside the tray (one that wraps a CardContent and its
 * CardFooter) is laid out as if it were not there (`display: contents`), so
 * its parts keep the tray's gap.

 */
const Card = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot='card'
            className={cn(
                'rounded-tray shadow-tray',
                'bg-tray text-card-foreground flex min-w-0 flex-col gap-1 p-1 text-sm [&>form]:contents',
                className
            )}
            {...props}
        />
    )
)
Card.displayName = 'Card'

export default Card
