import { cn } from '@/utils'
import { IconArrowDown, IconArrowUp, IconArrowsSort } from '@tabler/icons-react'
import { ReactNode } from 'react'

export type SortDirection = 'asc' | 'desc' | false

/** For a header cell's `aria-sort`. */
export const ariaSort = (sorted: SortDirection) =>
    sorted === 'asc'
        ? 'ascending'
        : sorted === 'desc'
          ? 'descending'
          : undefined

export const SortIcon = ({
    sorted,
    className,
}: {
    sorted: SortDirection
    className?: string
}) => {
    const Icon =
        sorted === 'desc'
            ? IconArrowDown
            : sorted === 'asc'
              ? IconArrowUp
              : IconArrowsSort

    return <Icon aria-hidden className={cn('size-3.5', className)} />
}

interface SortButtonProps {
    sorted: SortDirection
    /** The next direction: ascending, then descending, then the list's own order. */
    onSort: (next: SortDirection) => void
    children: ReactNode
    className?: string
}

/**
 * A column label that sorts its table.
 *
 * Plain label text that happens to be clickable, not a button box: the label
 * row is 13px text on the tray, and a 34px button in it would make the row
 * taller than its neighbors'. The arrow shows the current direction. An
 * unsorted column shows a faint two-way arrow, which darkens on hover.
 */
const SortButton = ({
    sorted,
    onSort,
    children,
    className,
}: SortButtonProps) => (
    <button
        type='button'
        className={cn(
            'group/sort hover:text-foreground focus-visible:shadow-focus -mx-1 inline-flex items-center gap-1 rounded-[5px] px-1 outline-none',
            sorted && 'text-foreground',
            className
        )}
        onClick={() =>
            onSort(
                sorted === 'asc' ? 'desc' : sorted === 'desc' ? false : 'asc'
            )
        }
    >
        {children}
        <SortIcon
            sorted={sorted}
            className={
                sorted
                    ? undefined
                    : 'text-faint transition-colors group-hover/sort:text-current group-focus-visible/sort:text-current'
            }
        />
    </button>
)

export default SortButton
