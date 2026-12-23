import { Column } from '@tanstack/react-table'
import { createContext, useContext } from 'react'

import SortButton from '@/components/ui/Table/SortButton.tsx'

interface DataTableColumnHeaderProps<TData, TValue> {
    column: Column<TData, TValue>
    title: string
    className?: string
}

/**
 * Set where a header is drawn as a name rather than a control: the phone
 * layout's sort menu lists the sortable columns by their headers.
 */
export const HeaderAsTextContext = createContext(false)

/**
 * Sortable column header. Toggles the column's sort state which — under the
 * table's `manualSorting` — flows through `tableProps` into the server query.
 * Opt-in per column, with `enableSorting: true` and an accessor.
 */
const DataTableColumnHeader = <TData, TValue>({
    column,
    title,
    className,
}: DataTableColumnHeaderProps<TData, TValue>) => {
    const isText = useContext(HeaderAsTextContext)

    if (isText) return title

    if (!column.getCanSort()) {
        return <div className={className}>{title}</div>
    }

    return (
        <SortButton
            sorted={column.getIsSorted()}
            onSort={next =>
                next
                    ? column.toggleSorting(next === 'desc')
                    : column.clearSorting()
            }
            className={className}
        >
            {title}
        </SortButton>
    )
}

export default DataTableColumnHeader
