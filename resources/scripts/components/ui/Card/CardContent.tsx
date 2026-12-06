import { cn } from '@/utils'
import { type VariantProps, cva } from 'class-variance-authority'
import { HTMLAttributes, forwardRef } from 'react'

const cardContentVariants = cva('', {
    variants: {
        variant: {
            /** Fields, a chart, an empty state: 16px all round. */
            default: 'p-4',
            /** Content that meets the card's edges and pads itself. */
            flush: 'p-0',
            /**
             * A card that holds one field, value box or notice on its own:
             * 12px round it, the field padding (Enroll board).
             */
            field: 'p-3',
            /**
             * A stack of rows (`CardRow`, `CardDetail`) divided by hairlines.
             * When the tray is stretched beside a taller one, the rows split
             * the extra height evenly instead of leaving it under the last.
             * The hairline sets its own colour, so a row that carries a
             * transparent border of its own (`Item`) still shows it.
             */
            rows: 'flex flex-col overflow-clip *:flex-1 [&>*+*]:border-t [&>*+*]:border-t-hairline',
        },
    },
    defaultVariants: {
        variant: 'default',
    },
})

type CardContentProps = HTMLAttributes<HTMLElement> &
    VariantProps<typeof cardContentVariants> & {
        /** `dl` for a list of `CardDetail` rows, `ul`/`ol` for a list. */
        as?: 'div' | 'dl' | 'ul' | 'ol' | 'section'
    }

/**
 * The white card inside a tray. `flex-1`, so a tray that is stretched to its
 * row's height hands the extra height to its card rather than leaving grey
 * under it. Several in one tray stack with the tray's 4px gap.
 */
const CardContent = forwardRef<HTMLElement, CardContentProps>(
    ({ as: Component = 'div', variant, className, ...props }, ref) => (
        <Component
            // The union of element types makes the ref unassignable to any one
            // of them, though every member is an HTMLElement.
            ref={ref as never}
            data-slot='card-content'
            data-variant={variant ?? 'default'}
            className={cn(
                'rounded-card shadow-card',
                'bg-card text-card-foreground min-w-0 flex-1',
                cardContentVariants({ variant }),
                className
            )}
            {...props}
        />
    )
)
CardContent.displayName = 'CardContent'

export { cardContentVariants }
export default CardContent
