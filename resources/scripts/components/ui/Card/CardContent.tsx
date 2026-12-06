import { cn } from '@/utils'
import { useMergedRefs } from '@base-ui/utils/useMergedRefs'
import { type VariantProps, cva } from 'class-variance-authority'
import { HTMLAttributes, forwardRef, useLayoutEffect, useRef } from 'react'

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
             *
             * When the tray is stretched beside a taller one, the rows split
             * the extra height evenly, but each grows by half its own height
             * at most (a 44px row to 66px). The rest goes to an empty filler
             * under the last row (`::after`, sized by `useRowCap`), so it
             * stays white. One row beside a tall card used to become 200px
             * with its content floating in the middle.
             *
             * The hairline is an inset shadow, not a border, so it adds no
             * height: a row holding a 28px control stays 44px.
             */
            rows: 'flex flex-col overflow-clip *:flex-[var(--row-grow,1)_1_auto] after:flex-[0_1_var(--row-filler,0px)] [&>*+*]:shadow-[inset_0_1px_0_var(--hairline)]',
        },
    },
    defaultVariants: {
        variant: 'default',
    },
})

/** How far a stretched row may grow, as a share of its own height. */
const ROW_GROWTH = 0.5

/**
 * Sizes the filler under the rows of a stretched `rows` card, so that each
 * row takes at most `ROW_GROWTH` of its height in extra and the filler the
 * rest. CSS cannot cap a row's growth without also capping its height, which
 * would squeeze a row whose content is taller than the cap, so the rows are
 * measured instead: with growth and filler switched off for one synchronous
 * read, which gives their natural heights and the spare height beside them.
 */
const useRowCap = (enabled: boolean) => {
    const ref = useRef<HTMLElement>(null)

    useLayoutEffect(() => {
        const card = ref.current
        if (!enabled || !card) return

        // `observe` restarts an element that is already observed, which would
        // report it again on every pass, so each row is observed once.
        const watched = new WeakSet<Element>()

        const measure = () => {
            card.style.setProperty('--row-grow', '0')
            card.style.setProperty('--row-filler', '0px')
            const rows = Array.from(card.children) as HTMLElement[]
            const heights = rows
                .map(row => row.offsetHeight)
                .filter(height => height > 0)
            const spare =
                card.clientHeight - heights.reduce((sum, h) => sum + h, 0)
            card.style.removeProperty('--row-grow')

            const growth = heights.length
                ? Math.min(
                      spare / heights.length,
                      Math.min(...heights) * ROW_GROWTH
                  )
                : 0
            const filler = Math.max(
                0,
                Math.floor(spare - growth * heights.length)
            )
            card.style.setProperty('--row-filler', `${filler}px`)

            // A row whose content changes while the card's height is fixed
            // does not resize the card, only its neighbours.
            rows.forEach(row => {
                if (watched.has(row)) return
                watched.add(row)
                observer.observe(row)
            })
        }

        const observer = new ResizeObserver(measure)
        observer.observe(card)

        return () => {
            observer.disconnect()
            card.style.removeProperty('--row-filler')
        }
    }, [enabled])

    return ref
}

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
    ({ as: Component = 'div', variant, className, ...props }, ref) => {
        const rowsRef = useRowCap(variant === 'rows')
        const mergedRef = useMergedRefs(ref, rowsRef)

        return (
            <Component
                // The union of element types makes the ref unassignable to
                // any one of them, though every member is an HTMLElement.
                ref={mergedRef as never}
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
    }
)
CardContent.displayName = 'CardContent'

export { cardContentVariants }
export default CardContent
