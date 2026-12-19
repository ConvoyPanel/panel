import { cn } from '@/utils'
import { IconArrowDown, IconArrowUp, IconArrowsSort } from '@tabler/icons-react'
import { Column } from '@tanstack/react-table'
import { HTMLAttributes } from 'react'

interface DataTableColumnHeaderProps<
    TData,
    TValue,
> extends HTMLAttributes<HTMLDivElement> {
    column: Column<TData, TValue>
    title: string
}

/**
 * Sortable column header. Toggles the column's sort state which — under the
 * table's `manualSorting` — flows through `tableProps` into the server query.
 * Opt-in per column; plain string headers stay non-sortable.
 *
 * Plain label text that happens to be clickable, not a button box: the label
 * row is 13px text on the tray, and a 34px button in it would make the row
 * taller than its neighbours'. The arrow shows the current direction. An
 * unsorted column shows a faint two-way arrow, which darkens on hover.
 */
const DataTableColumnHeader = <TData, TValue>({
    column,
    title,
    className,
}: DataTableColumnHeaderProps<TData, TValue>) => {
    if (!column.getCanSort()) {
        return <div className={className}>{title}</div>
    }

    const sorted = column.getIsSorted()
    const Icon =
        sorted === 'desc'
            ? IconArrowDown
            : sorted === 'asc'
              ? IconArrowUp
              : IconArrowsSort

    return (
        <button
            type='button'
            className={cn(
                'group/sort hover:text-foreground focus-visible:shadow-focus -mx-1 inline-flex items-center gap-1 rounded-[5px] px-1 outline-none',
                sorted && 'text-foreground',
                className
            )}
            onClick={() => column.toggleSorting(sorted === 'asc')}
        >
            {title}
            <Icon
                aria-hidden
                className={cn(
                    'size-3.5',
                    !sorted &&
                        'text-faint transition-colors group-hover/sort:text-current group-focus-visible/sort:text-current'
                )}
            />
        </button>
    )
}

export default DataTableColumnHeader
