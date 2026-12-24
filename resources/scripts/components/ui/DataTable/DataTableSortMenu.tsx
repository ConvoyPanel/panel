import { Trans } from '@lingui/react/macro'
import { Table, flexRender } from '@tanstack/react-table'

import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { SortIcon } from '@/components/ui/Table/SortButton.tsx'

import { HeaderAsTextContext } from './DataTableColumnHeader.tsx'

/** The list's own order, which is no sort at all. */
const DEFAULT = '__default__'

/**
 * The phone layout's label row. It has no column headers to click, so the
 * sortable columns are a menu, on the tray where the headers would be.
 */
const DataTableSortMenu = <TData,>({ table }: { table: Table<TData> }) => {
    const headers = table
        .getFlatHeaders()
        .filter(header => header.column.getCanSort())

    if (headers.length === 0) return null

    const [current] = table.getState().sorting
    const sorted = headers.find(header => header.column.id === current?.id)
    const title = (header: (typeof headers)[number]) =>
        flexRender(header.column.columnDef.header, header.getContext())

    return (
        <HeaderAsTextContext.Provider value={true}>
            <div className='text-muted-foreground flex px-4 pt-1.5 pb-2 text-[13px] @md:hidden'>
                <DropdownMenu>
                    <DropdownMenuTrigger className='focus-visible:shadow-focus relative -mx-1 inline-flex items-center gap-1 rounded-[5px] px-1 outline-none after:absolute after:-inset-x-3 after:-inset-y-3'>
                        <span>
                            <Trans context={'order a list'}>Sort</Trans>
                        </span>
                        {sorted && (
                            <span className='text-foreground'>
                                {title(sorted)}
                            </span>
                        )}
                        <SortIcon
                            sorted={
                                sorted && current
                                    ? current.desc
                                        ? 'desc'
                                        : 'asc'
                                    : false
                            }
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align='start' className='min-w-44'>
                        <DropdownMenuRadioGroup
                            value={sorted?.column.id ?? DEFAULT}
                            onValueChange={id =>
                                table.setSorting(
                                    id === DEFAULT
                                        ? []
                                        : [{ id, desc: current?.desc ?? false }]
                                )
                            }
                        >
                            <DropdownMenuRadioItem value={DEFAULT}>
                                <Trans context={'order of a list'}>
                                    Default
                                </Trans>
                            </DropdownMenuRadioItem>
                            {headers.map(header => (
                                <DropdownMenuRadioItem
                                    key={header.column.id}
                                    value={header.column.id}
                                >
                                    {title(header)}
                                </DropdownMenuRadioItem>
                            ))}
                        </DropdownMenuRadioGroup>
                        {sorted && (
                            <>
                                <DropdownMenuSeparator />
                                <DropdownMenuRadioGroup
                                    value={current?.desc ? 'desc' : 'asc'}
                                    onValueChange={direction =>
                                        table.setSorting([
                                            {
                                                id: sorted.column.id,
                                                desc: direction === 'desc',
                                            },
                                        ])
                                    }
                                >
                                    <DropdownMenuRadioItem value='asc'>
                                        <Trans>Ascending</Trans>
                                    </DropdownMenuRadioItem>
                                    <DropdownMenuRadioItem value='desc'>
                                        <Trans>Descending</Trans>
                                    </DropdownMenuRadioItem>
                                </DropdownMenuRadioGroup>
                            </>
                        )}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </HeaderAsTextContext.Provider>
    )
}

export default DataTableSortMenu
