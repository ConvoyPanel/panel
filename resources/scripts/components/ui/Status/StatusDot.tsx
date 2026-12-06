import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

/**
 * `success` running / online, `neutral` stopped, `warning` on its way
 * somewhere (starting, stopping), `danger` unreachable or failed, `info` in
 * progress (installing), `unknown` when nothing has been heard.
 */
export type StatusTone =
    | 'success'
    | 'neutral'
    | 'warning'
    | 'danger'
    | 'info'
    | 'unknown'

const dots: Record<StatusTone, string> = {
    success: 'bg-success',
    neutral: 'bg-placeholder',
    warning: 'bg-warning',
    danger: 'bg-danger',
    info: 'bg-focus',
    unknown: 'bg-placeholder/60',
}

const strongText: Record<StatusTone, string> = {
    success: 'text-success-text font-medium',
    neutral: '',
    warning: 'text-warning-text font-medium',
    danger: 'text-danger-text font-medium',
    info: 'text-info-text font-medium',
    unknown: '',
}

interface StatusDotProps extends HTMLAttributes<HTMLSpanElement> {
    tone: StatusTone
    /**
     * Colour the label with the state, at 500: beside a resource's name
     * ("Running" under the server's name), or for a state that needs someone
     * (Unreachable in a table). A healthy state in a table row keeps the
     * row's colour.
     */
    strong?: boolean
}

/**
 * Live state as a plain 7px dot and its label (Running, Stopped, Unreachable,
 * Unknown). No ring or halo around the dot. Conditions (Installing,
 * Suspended, Failed) are a `Badge` instead.
 *
 * The label is the text, not a tooltip: colour alone does not separate
 * stopped from unknown for everyone.
 */
const StatusDot = ({
    tone,
    strong = false,
    className,
    children,
    ...props
}: StatusDotProps) => (
    <span
        data-slot='status-dot'
        className={cn(
            'inline-flex items-center gap-[7px] whitespace-nowrap',
            strong && strongText[tone],
            className
        )}
        {...props}
    >
        <span
            aria-hidden
            className={cn('size-[7px] shrink-0 rounded-full', dots[tone])}
        />
        {children}
    </span>
)

export default StatusDot
