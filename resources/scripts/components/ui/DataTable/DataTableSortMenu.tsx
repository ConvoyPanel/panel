import { Table, flexRender } from '@tanstack/react-table'

import SortMenu from '@/components/ui/Table/SortMenu.tsx'

import { HeaderAsTextContext } from './DataTableColumnHeader.tsx'

/** The phone layout's sort menu, from the table's own columns. */
const DataTableSortMenu = <TData,>({ table }: { table: Table<TData> }) => (
    <HeaderAsTextContext.Provider value={true}>
        <SortMenu
            className='@md:hidden'
            sort={table.getState().sorting[0]}
            onSort={sort => table.setSorting(sort ? [sort] : [])}
            columns={table
                .getFlatHeaders()
                .filter(header => header.column.getCanSort())
                .map(header => ({
                    id: header.column.id,
                    title: flexRender(
                        header.column.columnDef.header,
                        header.getContext()
                    ),
                }))}
        />
    </HeaderAsTextContext.Provider>
)

export default DataTableSortMenu
