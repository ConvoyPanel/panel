import { cn } from '@/utils'
import { HTMLAttributes, ReactNode, forwardRef } from 'react'

/**
 * One row of a `CardContent variant='rows'`: at least 44px, 16px in from the
 * card's edges, contents spread across the row. Rows are divided by the
 * card's hairlines, never by gaps. The hairline is an inset shadow, so a 28px
 * control in the row (a copy button) keeps it at 44px without a negative
 * margin.
 */
const CardRow = forwardRef<HTMLDivElement, HTMLAttributes<HTMLDivElement>>(
    ({ className, ...props }, ref) => (
        <div
            ref={ref}
            data-slot='card-row'
            className={cn(
                'flex min-h-11 min-w-0 items-center justify-between gap-4 px-4 py-2',
                className
            )}
            {...props}
        />
    )
)
CardRow.displayName = 'CardRow'

interface CardDetailProps extends Omit<
    HTMLAttributes<HTMLDivElement>,
    'title'
> {
    /** The key, in the secondary colour. */
    label: ReactNode
    /** Classes for the value (`dd`). */
    valueClassName?: string
}

/**
 * A key/value row: the key muted on the left, the value in ink on the right.
 * Goes in `<CardContent variant='rows' as='dl'>`.
 */
const CardDetail = forwardRef<HTMLDivElement, CardDetailProps>(
    ({ label, valueClassName, className, children, ...props }, ref) => (
        <CardRow ref={ref} className={className} {...props}>
            <dt className={'text-muted-foreground shrink-0'}>{label}</dt>
            <dd
                className={cn(
                    'text-foreground min-w-0 text-right font-medium tabular-nums',
                    valueClassName
                )}
            >
                {children}
            </dd>
        </CardRow>
    )
)
CardDetail.displayName = 'CardDetail'

export { CardDetail }
export default CardRow
