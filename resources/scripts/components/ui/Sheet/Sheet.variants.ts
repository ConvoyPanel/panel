import { cva } from 'class-variance-authority'

/*
 * A sheet is a dialog on an edge: the same white surface, ring and shadow, the
 * dialog's radius on the two corners that face the page, and the drawer's
 * 340ms easing in and 220ms out. Under reduced motion it fades in place.
 *
 * Base UI drives enter/exit from data-starting-style/data-ending-style;
 * Radix's data-[state=open]/[state=closed] does not exist here and would
 * silently never match. Slide offsets are plain translates so both phases
 * share one rule.
 *
 * A sheet opened from inside another (Base UI nests them) slides over it, and
 * the one underneath steps back by 1.5rem so its edge shows behind the new one.
 */
const sheetVariants = cva(
    [
        'bg-popover text-popover-foreground shadow-dialog fixed z-50 gap-4 p-5 pb-[max(1.25rem,var(--safe-bottom))] text-sm outline-none',
        'ease-drawer transition-[translate,opacity] duration-[340ms] data-ending-style:duration-[220ms]',
        'motion-reduce:duration-150 motion-reduce:data-ending-style:opacity-0 motion-reduce:data-starting-style:opacity-0',
    ],
    {
        variants: {
            side: {
                top: 'rounded-b-dialog inset-x-0 top-0 motion-safe:data-ending-style:-translate-y-full motion-safe:data-starting-style:-translate-y-full data-nested-dialog-open:translate-y-6',
                bottom: 'rounded-t-dialog inset-x-0 bottom-0 motion-safe:data-ending-style:translate-y-full motion-safe:data-starting-style:translate-y-full data-nested-dialog-open:-translate-y-6',
                left: 'rounded-r-dialog inset-y-0 left-0 h-full w-3/4 motion-safe:data-ending-style:-translate-x-full motion-safe:data-starting-style:-translate-x-full data-nested-dialog-open:translate-x-6 sm:max-w-sm',
                right: 'rounded-l-dialog inset-y-0 right-0 h-full w-3/4 pr-[max(1.25rem,var(--safe-right))] motion-safe:data-ending-style:translate-x-full motion-safe:data-starting-style:translate-x-full data-nested-dialog-open:-translate-x-6 sm:max-w-sm',
            },
        },
        defaultVariants: {
            side: 'right',
        },
    }
)

export default sheetVariants
