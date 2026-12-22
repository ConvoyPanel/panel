import { useLingui } from '@lingui/react/macro'
import { Table } from '@tanstack/react-table'

import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/Select'

import PaginationFooter from './PaginationFooter.tsx'

interface DataTablePaginationProps<TData> {
    table: Table<TData>
    /** Records across every page; falls back to the rows on this page. */
    total?: number
    perPageOptions?: number[]
    showPerPageOptions?: boolean
}

/** The DataTable's tray footer. See `PaginationFooter`. */
const DataTablePagination = <TData,>({
    table,
    total,
    perPageOptions = [10, 20, 30, 40, 50],
    showPerPageOptions,
}: DataTablePaginationProps<TData>) => {
    const { t } = useLingui()
    const { pageIndex, pageSize } = table.getState().pagination
    const perPageItems = perPageOptions.map(size => ({
        value: `${size}`,
        label: size,
    }))
    const pageCount = table.getPageCount()

    return (
        <PaginationFooter
            page={pageIndex + 1}
            perPage={pageSize}
            total={total ?? table.getRowModel().rows.length}
            pageCount={pageCount > 0 ? pageCount : undefined}
            onPageChange={page => table.setPageIndex(page - 1)}
        >
            {showPerPageOptions && (
                <Select
                    items={perPageItems}
                    value={`${pageSize}`}
                    onValueChange={value => {
                        if (!value) return
                        table.setPageSize(Number(value))
                    }}
                >
                    <SelectTrigger
                        className={'h-7 w-[70px]'}
                        aria-label={t`Rows per page`}
                    >
                        <SelectValue placeholder={pageSize} />
                    </SelectTrigger>
                    <SelectContent side='top' alignItemWithTrigger={false}>
                        {perPageItems.map(item => (
                            <SelectItem key={item.value} value={item.value}>
                                {item.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            )}
        </PaginationFooter>
    )
}

export default DataTablePagination
