import { cn } from '@/utils'
import { HTMLAttributes, forwardRef } from 'react'

/**
 * The look of a table that is a tray's content (`CardTable`, `DataTable`):
 * the column labels sit on the tray's gray as its label row, and the body
 * cells form the white card under them, with the card's 1px ring and 8px
 * corners drawn on the outer cells and a hairline between rows.
 *
 * It is drawn on the cells rather than with a box behind the body so the
 * labels and the rows stay one table: one set of column widths, one
 * horizontal scroll, sticky labels that stick to the same box the rows
 * scroll in. `border-separate` because collapsed borders cannot be rounded.
 *
 * Hover and selection paint the cells (a row's own background is hidden
 * behind them) with opaque colors, so a selected row never shows the tray
 * through it.
 */
const trayTable = [
    'border-separate border-spacing-0',
    '[&>thead>tr>th]:h-auto [&>thead>tr>th]:pt-1.5 [&>thead>tr>th]:pb-2',
    '[&>tbody>tr>td]:bg-card',
    '[&>tbody>tr:first-child>td]:border-t [&>tbody>tr:first-child>td]:border-t-edge',
    // No hairline over CardTable's filler: the spare height under the last
    // row is the card going on, not another row.
    '[&>tbody>tr:not(:first-child):not([data-slot=table-filler])>td]:border-t',
    '[&>tbody>tr:last-child>td]:border-b [&>tbody>tr:last-child>td]:border-b-edge',
    '[&>tbody>tr>td:first-child]:border-l [&>tbody>tr>td:first-child]:border-l-edge',
    '[&>tbody>tr>td:last-child]:border-r [&>tbody>tr>td:last-child]:border-r-edge',
    '[&>tbody>tr:first-child>td:first-child]:rounded-tl-card',
    '[&>tbody>tr:first-child>td:last-child]:rounded-tr-card',
    '[&>tbody>tr:last-child>td:first-child]:rounded-bl-card',
    '[&>tbody>tr:last-child>td:last-child]:rounded-br-card',
    '[&>tbody>tr:not([data-slot=table-filler]):hover>td]:bg-panel',
    '[&>tbody>tr[data-state=selected]>td]:bg-[color-mix(in_srgb,var(--focus)_5%,var(--card))]',
].join(' ')

/**
 * For a table whose columns don't fit on a phone: there, a row's cells wrap
 * into lines instead of running past the card's edge. The cells stay in order
 * on the first line; one with `max-sm:order-1` ends it, and those with
 * `max-sm:order-2` or more go under it.
 */
const foldedRows = [
    'max-sm:block max-sm:[&>thead]:hidden max-sm:[&>tbody]:block',
    'max-sm:[&>tbody>tr]:flex max-sm:[&>tbody>tr]:flex-wrap max-sm:[&>tbody>tr]:items-center max-sm:[&>tbody>tr]:gap-x-3 max-sm:[&>tbody>tr]:gap-y-1 max-sm:[&>tbody>tr]:px-4 max-sm:[&>tbody>tr]:py-3',
    // Ends the first line.
    "max-sm:[&>tbody>tr]:after:order-1 max-sm:[&>tbody>tr]:after:basis-full max-sm:[&>tbody>tr]:after:content-['']",
    'max-sm:[&>tbody>tr>td]:block max-sm:[&>tbody>tr>td]:h-auto max-sm:[&>tbody>tr>td]:w-auto max-sm:[&>tbody>tr>td]:max-w-full max-sm:[&>tbody>tr>td]:p-0',
    'max-sm:[&>tbody>tr>td:empty]:hidden',
].join(' ')

interface TableProps extends HTMLAttributes<HTMLTableElement> {
    /**
     * `tray` when the table is the content of a `Card` (labels in the tray,
     * rows in a white card). `plain` when it sits inside a `CardContent`.
     */
    variant?: 'plain' | 'tray'
    /** Classes for the horizontal scroll box around the table. */
    containerClassName?: string
}

/**
 * Scrolls sideways inside its own box rather than pushing the page wider:
 * machine values do not wrap, and a row of them outruns a phone.
 */
const Table = forwardRef<HTMLTableElement, TableProps>(
    ({ className, containerClassName, variant = 'plain', ...props }, ref) => (
        <div
            data-slot='table-container'
            className={cn(
                'relative w-full overflow-x-auto',
                containerClassName
            )}
        >
            <table
                ref={ref}
                data-slot='table'
                data-variant={variant}
                className={cn(
                    'w-full caption-bottom text-sm',
                    variant === 'tray' && trayTable,
                    className
                )}
                {...props}
            />
        </div>
    )
)
Table.displayName = 'Table'

export { foldedRows, trayTable }
export default Table
