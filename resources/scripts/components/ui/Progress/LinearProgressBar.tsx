import { cn } from '@/utils'
import { Progress } from '@base-ui/react/progress'
import { forwardRef } from 'react'

type LinearProgressBarProps = Omit<Progress.Root.Props, 'value'> & {
    value?: number | null
    /**
     * The fill's colour class. Ink by default; a meter for one resource takes
     * that resource's series colour (`bg-chart-memory`), and a capacity tone
     * (`bg-warning`, `bg-danger`) when it runs hot.
     */
    indicatorClassName?: string
}

/**
 * A meter: a 4px track with a fill (Node and Main boards).
 *
 * The fill is full width and slides in from the left, so a new value
 * retargets in 500ms ease-in-out on the transform alone and the fill's right
 * end keeps its radius at every value. The figure beside the meter changes at
 * once: digits snap, they do not count up (Motion board).
 *
 * Base UI's own Indicator is not used: it sizes itself with an inline width,
 * which would animate layout rather than a transform. Root still carries the
 * progressbar role and aria values. With no value the track stays empty.
 */
const LinearProgressBar = forwardRef<HTMLDivElement, LinearProgressBarProps>(
    ({ className, indicatorClassName, value = null, ...props }, ref) => {
        const percent = value === null ? 0 : Math.min(100, Math.max(0, value))

        return (
            <Progress.Root
                ref={ref}
                value={value}
                className={cn(
                    'bg-segment relative h-1 w-full overflow-hidden rounded-[2px]',
                    className
                )}
                {...props}
            >
                <div
                    data-slot='progress-fill'
                    className={cn(
                        'bg-foreground absolute inset-0 rounded-[2px]',
                        'transition-transform duration-500 ease-[cubic-bezier(0.65,0,0.35,1)] motion-reduce:transition-none',
                        indicatorClassName
                    )}
                    style={{ transform: `translateX(${percent - 100}%)` }}
                />
            </Progress.Root>
        )
    }
)
LinearProgressBar.displayName = 'LinearProgressBar'

export default LinearProgressBar
