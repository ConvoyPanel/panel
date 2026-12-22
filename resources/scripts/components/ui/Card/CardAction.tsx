import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

import { trayControls } from './tray.ts'

/**
 * The right-hand slot of a `CardHeader`: a 28px button or menu, or a short
 * aside in 13px muted text (a count, "Optional", a state).
 *
 * It is centered on the title's line and its negative margin keeps a 28px
 * control from making the 36px row taller. A button sits 8px in from the
 * card's right edge, the same inset as a footer button; text keeps the
 * title row's 16px. A segmented control at the end sits flush with the
 * card's right edge, 4px inside the tray on the top and right (Main board).
 */
const CardAction = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot='card-action'
            className={cn(
                'text-hint',
                trayControls,
                'text-muted-foreground col-start-2 row-span-2 row-start-1 -my-2 flex items-center justify-end gap-2 self-center justify-self-end tabular-nums has-[[data-slot=button]]:-mr-2',
                // A segmented control at the end is flush with the card's
                // right edge, 4px inside the tray, like a nested control.
                'has-[>[data-slot=segmented-control]:last-child]:-mr-4',
                className
            )}
            {...props}
        />
    )
)
CardAction.displayName = 'CardAction'

export default CardAction
