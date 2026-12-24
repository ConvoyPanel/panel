import { cn } from '@/utils'
import * as TooltipPrimitive from '@radix-ui/react-tooltip'
import {
    ComponentPropsWithoutRef,
    ElementRef,
    MouseEvent,
    PointerEvent,
    forwardRef,
    useRef,
} from 'react'

import { useTooltipState } from './Tooltip'

interface Props extends ComponentPropsWithoutRef<
    typeof TooltipPrimitive.Trigger
> {
    /**
     * Whether a tap opens the tooltip. A button or link that does something
     * keeps its tap (its name has to say what it does); anything else has
     * nothing better to do with it.
     */
    openOnTap?: boolean
}

const DOES_SOMETHING = 'a[href], button:not([aria-disabled=true])'

/**
 * Radix renders the trigger as a bare `<button>` with no `type`, which HTML
 * defaults to `submit`. A tooltip dropped inside a form — the node settings
 * status indicator, for one — then saves the form when it is clicked. Default
 * to `button`, leaving `asChild` alone so the attribute never lands on a child
 * that isn't a button.
 */
const TooltipTrigger = forwardRef<
    ElementRef<typeof TooltipPrimitive.Trigger>,
    Props
>(
    (
        {
            className,
            type,
            asChild,
            openOnTap,
            onPointerDown,
            onClick,
            ...props
        },
        ref
    ) => {
        const state = useTooltipState()
        const tap = useRef({ isTouch: false, wasOpen: false })

        const handlePointerDown = (event: PointerEvent<HTMLButtonElement>) => {
            tap.current = {
                isTouch: event.pointerType === 'touch',
                wasOpen: state?.open ?? false,
            }
            onPointerDown?.(event)
        }

        const handleClick = (event: MouseEvent<HTMLButtonElement>) => {
            onClick?.(event)

            const opens =
                openOnTap ??
                !(asChild && event.currentTarget.matches(DOES_SOMETHING))

            if (!opens || !tap.current.isTouch || tap.current.wasOpen) return

            // After Radix, which closes on every click.
            setTimeout(() => state?.setOpen(true))
        }

        return (
            <TooltipPrimitive.Trigger
                ref={ref}
                asChild={asChild}
                type={asChild ? type : (type ?? 'button')}
                data-tooltip={''}
                {...props}
                // Only text that explains itself: it takes fewer of the taps around
                // it than a link or a button does.
                className={cn(
                    !asChild && 'pointer-coarse:after:-inset-y-1',
                    className
                )}
                onPointerDown={handlePointerDown}
                onClick={handleClick}
            />
        )
    }
)
TooltipTrigger.displayName = TooltipPrimitive.Trigger.displayName

export default TooltipTrigger
