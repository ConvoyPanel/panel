import { cn } from '@/utils'
import { ReactNode } from 'react'

import { TablerIcon } from '@/lib/tabler.ts'

import {
    Card,
    CardAction,
    CardContent,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'

interface Props {
    title: ReactNode
    icon: TablerIcon
    children?: ReactNode
    /**
     * What the figure above is measured against -- its denominator, and at
     * most one other fact worth the room.
     *
     * Every tile in the row fills this. A reading with nothing to read it
     * against ("5%") left the bottom half of a stretched tile empty and told
     * the reader nothing about whether the number was fine.
     */
    context?: ReactNode
    /**
     * A meter for the value above it, drawn in the rail.
     *
     * Deliberately not a `CardFooter`: that sits in the tray, under the
     * card, apart from the number it measures. The rail sits closer to
     * the figure than the old in-flow bar did, and costs the tile no height.
     */
    meter?: ReactNode
    /**
     * A trend for the value above it, drawn in the rail. Unlike `meter` it
     * bleeds to the card's side edges, as on the admin overview's metric
     * tiles: it is a backdrop to the figure rather than a reading of its own.
     */
    trend?: ReactNode
    /**
     * Tighter padding for a dense row.
     *
     * The default sizing (`@sm:px-5`) is set for the two-up rows on the server
     * overview. A five-up row makes each tile ~180px wide, and at that width the roomier
     * padding is more of the card's height than the number it is wrapping. Same shell, same
     * type scale -- only the padding moves, and only where the row asks for it.
     */
    compact?: boolean
    className?: string
}

/*
 * The rail: a fixed band along the card's bottom edge that every tile
 * reserves and only some tiles draw into.
 *
 * It exists because a grid row is as tall as its tallest tile. When the trend
 * reserved a 32px floor and the meter added its own 17px in flow, the two
 * tiles carrying neither -- server state, and bandwidth on an unlimited
 * allowance -- came up short by that much, and the leftover showed up as a gap
 * with nowhere good to put it: under the caption it read as a missing element,
 * and above the caption it read as a hole in the middle of the card.
 *
 * So neither one is in flow. Every tile is title, figure, caption, rail, at
 * exactly the same height, and a tile with nothing to draw there simply has
 * the same bottom padding as its neighbours rather than a band of dead space.
 */
const RAIL = 'absolute inset-x-0 bottom-0 h-8'

const StatisticCard = ({
    title,
    icon: Icon,
    children,
    context,
    meter,
    trend,
    compact = false,
    className,
}: Props) => {
    return (
        <Card className={className}>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
                <CardAction>
                    <Icon className='text-faint size-4 shrink-0' />
                </CardAction>
            </CardHeader>
            <CardContent
                className={cn(
                    /* Positioned and clipped, so the rail can be laid over
                       the card's own bottom edge and follow its rounded
                       corners. The bottom padding is the rail, the same on
                       every tile whether or not anything is drawn in it. */
                    'relative flex flex-col overflow-hidden pb-8',
                    !compact && '@sm:px-5 @5xl:px-4'
                )}
            >
                {children}
                {context && (
                    <p className='text-muted-foreground text-hint mt-auto truncate pt-1 tabular-nums'>
                        {context}
                    </p>
                )}

                {trend && (
                    <div className={cn(RAIL, 'pointer-events-none')}>
                        {trend}
                    </div>
                )}
                {meter && (
                    <div
                        className={cn(
                            RAIL,
                            'flex items-center px-4',
                            !compact && '@sm:px-5 @5xl:px-4'
                        )}
                    >
                        {meter}
                    </div>
                )}
            </CardContent>
        </Card>
    )
}

export default StatisticCard
