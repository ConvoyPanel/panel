import { useControllableState } from '@/hooks/use-controllable-state.ts'
import useListMemory, { useRowMemory } from '@/hooks/use-list-memory.ts'
import useRowTransition from '@/hooks/use-row-transition.ts'
import { DataTableProps } from '@/types/data-table.ts'
import { cn } from '@/utils'
import { getCommonPinningStyles } from '@/utils/data-table.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import {
    ColumnDef,
    ColumnFiltersState,
    OnChangeFn,
    PaginationState,
    RowSelectionState,
    SortingState,
    Updater,
    VisibilityState,
    flexRender,
    getCoreRowModel,
    useReactTable,
} from '@tanstack/react-table'
import { useEffect, useMemo, useRef, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { Checkbox } from '@/components/ui/Checkbox'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import { Item } from '@/components/ui/Item'
import Skeleton from '@/components/ui/Skeleton.tsx'
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/Table'
import { ariaSort } from '@/components/ui/Table/SortButton.tsx'
import { openRow, pressedRow } from '@/components/ui/Table/open-row.ts'
import { RowNameProvider, rowName } from '@/components/ui/Table/row-name.ts'
import { toast } from '@/components/ui/Toast'

import DataTableFilteredEmpty from './DataTableFilteredEmpty.tsx'
import DataTablePagination from './DataTablePagination'
import DataTableSortMenu from './DataTableSortMenu.tsx'
import DataTableToolbar from './DataTableToolbar.tsx'

/**
 * Adapts a plain `(value: T) => void` setter into react-table's `OnChangeFn<T>`,
 * resolving the incoming updater against the current value.
 */
const asChangeFn =
    <T,>(current: T, set: (value: T) => void): OnChangeFn<T> =>
    updater =>
        set(
            typeof updater === 'function'
                ? (updater as (old: T) => T)(current)
                : updater
        )

const selectionColumn = <TData,>(): ColumnDef<TData> => ({
    id: 'select',
    header: ({ table }) => (
        <Checkbox
            checked={table.getIsAllPageRowsSelected()}
            indeterminate={table.getIsSomePageRowsSelected()}
            onCheckedChange={value => table.toggleAllPageRowsSelected(!!value)}
            aria-label={t`Select all`}
            className='translate-y-[2px]'
        />
    ),
    cell: ({ row }) => {
        const name = rowName(row.original)

        return (
            <Checkbox
                checked={row.getIsSelected()}
                onCheckedChange={value => row.toggleSelected(!!value)}
                aria-label={name ? t`Select ${name}` : t`Select row`}
                className='translate-y-[2px]'
            />
        )
    },
    enableSorting: false,
    enableHiding: false,
    size: 32,
})

/**
 * A row's identity across a re-sort or a refetch: the record's own id, so the
 * same record keeps the same <tr> and can be seen moving. The index is the
 * fallback for records that have neither an `id` nor a `uuid`.
 */
const rowId = (row: unknown, index: number) => {
    const { id, uuid } = row as { id?: string | number; uuid?: string }

    return String(id ?? uuid ?? index)
}

const DataTable = <TData,>({
    data: incomingData,
    columns,
    initialState,
    filterFields,
    skeletonRows = 5,
    listName = 'table',
    perPageOptions,
    showPerPageOptions,
    toolbar,
    searchable,
    searchPlaceholder,
    query: _query,
    setQuery: _setQuery,
    isSearchPending = false,
    paginated,
    page: _page,
    setPage: _setPage,
    perPage: _perPage,
    setPerPage: _setPerPage,
    sorting: _sorting,
    setSorting: _setSorting,
    columnFilters: _columnFilters,
    setColumnFilters: _setColumnFilters,
    rowSelection: _rowSelection,
    setRowSelection: _setRowSelection,
    columnVisibility: _columnVisibility,
    setColumnVisibility: _setColumnVisibility,
    enableRowSelection = false,
    bulkActions,
    loadAllRows,
    isPlaceholderData = false,
    isError = false,
    onRetry,
    errorState,
    rightActions,
    mobileAction,
    emptyState,
    filteredEmptyState,
    mobileRow,
    notice,
    ...props
}: DataTableProps<TData>) => {
    const rowsRef = useRef<HTMLDivElement>(null)
    const incomingRows = !incomingData
        ? null
        : Array.isArray(incomingData)
          ? incomingData
          : incomingData.items
    const [query, setQuery] = useControllableState({
        prop: _query,
        defaultProp: '',
        onChange: _setQuery,
    })

    const [page, setPage] = useControllableState({
        prop: _page,
        defaultProp: 1,
        onChange: _setPage,
    })

    const [perPage, setPerPage] = useControllableState({
        prop: _perPage,
        defaultProp: 20,
        onChange: _setPerPage,
    })

    const [sorting, setSorting] = useControllableState<SortingState>({
        prop: _sorting,
        defaultProp: [],
        onChange: _setSorting as ((state: SortingState) => void) | undefined,
    })

    const [rowSelection, setRowSelection] =
        useControllableState<RowSelectionState>({
            prop: _rowSelection,
            defaultProp: {},
            onChange: _setRowSelection as
                | ((state: RowSelectionState) => void)
                | undefined,
        })

    const [columnVisibility, setColumnVisibility] =
        useControllableState<VisibilityState>({
            prop: _columnVisibility,
            defaultProp: {},
            onChange: _setColumnVisibility as
                | ((state: VisibilityState) => void)
                | undefined,
        })

    const [columnFilters, setColumnFilters] =
        useControllableState<ColumnFiltersState>({
            prop: _columnFilters,
            defaultProp: [],
            onChange: _setColumnFilters as
                | ((state: ColumnFiltersState) => void)
                | undefined,
        })

    // The search and filters the rows on screen answer. Rows kept from before
    // are no sign of a search by themselves: sorting and paging keep them too.
    const filter = JSON.stringify([query, columnFilters])
    const [answered, setAnswered] = useState({ query, filter })
    const isAnswered = !!incomingData && !isPlaceholderData && !isSearchPending
    if (isAnswered && answered.filter !== filter) setAnswered({ query, filter })

    // The rows on screen, which trail the props by one render when they change,
    // so the change can be animated.
    const data = useRowTransition(
        incomingData,
        incomingRows?.map(rowId) ?? null,
        rowsRef,
        isAnswered ? filter : answered.filter
    )

    // The rows behind the selection, since the table only knows this page's.
    const [picked, setPicked] = useState<Record<string, TData>>({})
    const [isSelectingAll, setIsSelectingAll] = useState(false)

    const resolvedColumns = useMemo(
        () =>
            enableRowSelection
                ? [selectionColumn<TData>(), ...columns]
                : columns,
        [enableRowSelection, columns]
    )

    const resolvedData = !data ? [] : Array.isArray(data) ? data : data.items
    const pageCount = !Array.isArray(data)
        ? (data?.pagination.totalPages ?? -1)
        : -1

    const onPage = Object.fromEntries(
        resolvedData.map((row, i) => [rowId(row, i), row])
    )
    const onRowSelectionChange = (selection: RowSelectionState) => {
        setPicked(
            Object.fromEntries(
                Object.keys(selection)
                    .map(id => [id, onPage[id] ?? picked[id]] as const)
                    .filter(([, row]) => row !== undefined)
            )
        )
        setRowSelection(selection)
    }

    const pagination: PaginationState = {
        pageIndex: page! - 1,
        pageSize: perPage!,
    }

    const onPaginationChange = (updaterOrValue: Updater<PaginationState>) => {
        const updatedPagination =
            updaterOrValue instanceof Function
                ? updaterOrValue(pagination!)
                : updaterOrValue

        setPage(updatedPagination.pageIndex + 1)
        setPerPage(updatedPagination.pageSize)
    }

    // A link or a reload can ask for a page the list no longer has.
    const isPastEnd =
        !!incomingData &&
        !isPlaceholderData &&
        !Array.isArray(incomingData) &&
        incomingData.pagination.totalPages > 0 &&
        page! > incomingData.pagination.totalPages
    useEffect(() => {
        if (isPastEnd) setPage(pageCount)
    }, [isPastEnd])

    const table = useReactTable({
        ...props,
        columns: resolvedColumns,
        data: resolvedData,
        pageCount,
        defaultColumn: {
            /*
             * react-table's column-sizing feature merges `size: 150` into every
             * column's def, so a column cannot otherwise be asked whether it
             * actually declared a width. Blanking it here means `columnDef.size`
             * is set only where a column really asked for one, which is what
             * `getCommonPinningStyles` emits a CSS width from. `getSize()` still
             * falls back to 150 for the pinning offsets that need a number.
             */
            size: undefined,
            // Off unless a column asks for it: an accessor alone would make
            // it sortable, and the server refuses a sort it doesn't have.
            enableSorting: false,
            ...props.defaultColumn,
        },
        getRowId: rowId,
        initialState: {
            columnPinning: { right: ['actions'] },
            ...initialState,
        },
        state: {
            sorting,
            columnVisibility,
            rowSelection,
            columnFilters,
            globalFilter: query,
            pagination,
        },
        getCoreRowModel: getCoreRowModel(),
        enableRowSelection,
        onRowSelectionChange: asChangeFn(
            rowSelection ?? {},
            onRowSelectionChange
        ),
        onSortingChange: asChangeFn(sorting ?? [], setSorting),
        onColumnFiltersChange: asChangeFn(
            columnFilters ?? [],
            setColumnFilters
        ),
        onColumnVisibilityChange: asChangeFn(
            columnVisibility ?? {},
            setColumnVisibility
        ),
        onGlobalFilterChange: setQuery,
        onPaginationChange,
        manualPagination: true,
        manualSorting: true,
        manualFiltering: true,
    })

    // A link can name a sort this list doesn't have, such as a bookmark from
    // before a column was renamed. The API refuses it, so the list goes back
    // to its own order.
    const hasUnknownSort = !!sorting?.some(
        ({ id }) =>
            !table
                .getAllLeafColumns()
                .some(column => column.id === id && column.getCanSort())
    )
    useEffect(() => {
        if (hasUnknownSort) setSorting([])
    }, [hasUnknownSort, setSorting])

    const selectedRows = Object.entries(rowSelection ?? {}).flatMap(
        ([id, isSelected]) => {
            const row = onPage[id] ?? picked[id]

            return isSelected && row !== undefined ? [row] : []
        }
    )
    const selectedCount = selectedRows.length
    // Gray rows while it loads: as many as came the last time, in columns as
    // wide as they were.
    const visibleColumns = table.getVisibleLeafColumns()
    const remembered = useListMemory(
        isAnswered && !query && !columnFilters?.length
            ? Array.isArray(incomingData)
                ? incomingData.length
                : incomingData.pagination.total
            : undefined,
        listName
    )
    const placeholders = Math.min(remembered || skeletonRows, perPage!)
    const { widths: columnWidths, phoneRow } = useRowMemory(
        rowsRef,
        visibleColumns.length,
        resolvedData.length > 0,
        listName
    )

    const showBulkBar =
        enableRowSelection && !!bulkActions && selectedRows.length > 0

    const rows = table.getRowModel().rows
    const isFiltered = !!query || (columnFilters?.length ?? 0) > 0
    const hasNoRows = !!data && rows.length === 0

    const clearFilters = () => {
        setQuery('')
        setColumnFilters([])
    }

    const selectAll = async () => {
        const criteria = () => {
            const { globalFilter, columnFilters } = table.getState()

            return JSON.stringify([globalFilter, columnFilters])
        }
        const asked = criteria()

        setIsSelectingAll(true)
        try {
            const all = await loadAllRows!()
            // The filters moved on while it was reading.
            if (asked !== criteria()) return

            const byId = Object.fromEntries(
                all.map((row, i) => [rowId(row, i), row])
            )
            setPicked(byId)
            setRowSelection(
                Object.fromEntries(Object.keys(byId).map(id => [id, true]))
            )
        } catch {
            toast.add({ title: t`Couldn't select them all`, type: 'error' })
        } finally {
            setIsSelectingAll(false)
        }
    }

    if (!data && isError && !hasUnknownSort) {
        return (
            <>
                {errorState ?? (
                    <Card>
                        <CardContent>
                            <CollectionErrorState onRetry={onRetry} />
                        </CardContent>
                    </Card>
                )}
            </>
        )
    }

    /**
     * An unfiltered empty collection has nothing to search, filter, or
     * paginate, so the contextual empty state stands in for the whole table
     * rather than rendering as a row inside an otherwise-functional shell.
     */
    if (hasNoRows && !isFiltered && emptyState) {
        return <>{emptyState}</>
    }

    // Likely empty again, so it holds that place, unseen, rather than show a
    // table that won't come.
    if (!data && remembered === 0 && !isFiltered && emptyState) {
        return (
            <div inert className={'invisible'}>
                {emptyState}
            </div>
        )
    }

    const noRowsContent =
        hasNoRows && isFiltered
            ? (filteredEmptyState ?? (
                  <DataTableFilteredEmpty onClear={clearFilters} />
              ))
            : null

    const total = Array.isArray(data)
        ? data.length
        : (data?.pagination.total ?? 0)

    return (
        <div className='@container flex min-w-0 flex-col gap-5'>
            {toolbar && (
                <DataTableToolbar
                    filterFields={filterFields}
                    searchable={searchable}
                    searchPlaceholder={searchPlaceholder}
                    isSearching={!isAnswered && answered.query !== query}
                    rightActions={rightActions}
                    mobileAction={mobileAction}
                    table={table}
                />
            )}
            {enableRowSelection && !!bulkActions && (
                /*
                 * The selection bar floats rather than sitting in the flow: as a
                 * flow child it pushed the table (and the whole page under it)
                 * down by its own height the instant a row was ticked. Fixed to
                 * the viewport also keeps it reachable on a long table, where a
                 * bar pinned above the rows would have scrolled out of sight
                 * while the selection was still live.
                 *
                 * Glass, like every layer that floats over content (the Frost
                 * board). Kept mounted and faded so it has an exit transition as
                 * well as an enter one; `pointer-events-none` on the wrapper
                 * means the idle state never swallows clicks meant for the page.
                 */
                <div
                    inert={!showBulkBar}
                    className={cn(
                        'pointer-events-none fixed inset-x-0 bottom-[max(1.5rem,calc(var(--safe-bottom)+0.5rem))] z-50 flex justify-center px-4',
                        'transition-[opacity,translate] duration-150 ease-out motion-reduce:transition-none',
                        showBulkBar
                            ? 'translate-y-0 opacity-100'
                            : 'translate-y-2 opacity-0'
                    )}
                >
                    <div
                        className={cn(
                            'glass rounded-tray',
                            'flex max-w-full items-center gap-0.5 py-1 pr-1 pl-3.5',
                            '[&_[data-slot=button]]:h-8 [&_[data-slot=button]]:px-2.5',
                            showBulkBar && 'pointer-events-auto'
                        )}
                    >
                        <span className='text-foreground mr-2 flex flex-col items-start font-medium whitespace-nowrap tabular-nums'>
                            <Trans>{selectedCount} selected</Trans>
                            {loadAllRows && selectedCount < total && (
                                <button
                                    type='button'
                                    onClick={selectAll}
                                    disabled={isSelectingAll}
                                    className='text-hint text-muted-foreground hover:text-foreground font-normal underline underline-offset-4 disabled:opacity-50'
                                >
                                    <Trans>Select all {total}</Trans>
                                </button>
                            )}
                        </span>
                        <span
                            aria-hidden
                            className='bg-edge/70 mr-0.5 h-[18px] w-px shrink-0'
                        />
                        {/* Scrolls on a phone too narrow for them, so
                            the clear button stays in reach. */}
                        <div className='clip-slack no-scrollbar flex min-w-0 items-center gap-0.5 overflow-x-auto overflow-y-hidden'>
                            {bulkActions(selectedRows, () =>
                                table.resetRowSelection()
                            )}
                        </div>
                        <Button
                            variant='ghost'
                            size='icon'
                            className='size-8 shrink-0'
                            onClick={() => table.resetRowSelection()}
                            aria-label={t`Clear selection`}
                        >
                            <IconX className='size-3.5' />
                        </Button>
                    </div>
                </div>
            )}
            <Card ref={rowsRef}>
                {notice}
                {mobileRow && !hasNoRows && <DataTableSortMenu table={table} />}
                <div
                    className={cn(
                        'flex min-w-0 flex-col',
                        mobileRow && 'hidden @md:flex'
                    )}
                >
                    <Table variant={'tray'}>
                        <TableHeader>
                            {table.getHeaderGroups().map(headerGroup => (
                                <TableRow key={headerGroup.id}>
                                    {headerGroup.headers.map(header => (
                                        <TableHead
                                            key={header.id}
                                            colSpan={header.colSpan}
                                            aria-sort={ariaSort(
                                                header.column.getIsSorted()
                                            )}
                                            style={{
                                                ...getCommonPinningStyles({
                                                    column: header.column,
                                                }),
                                                textAlign:
                                                    header.column.columnDef.meta
                                                        ?.align ?? 'left',
                                            }}
                                        >
                                            {header.isPlaceholder
                                                ? null
                                                : flexRender(
                                                      header.column.columnDef
                                                          .header,
                                                      header.getContext()
                                                  )}
                                        </TableHead>
                                    ))}
                                </TableRow>
                            ))}
                        </TableHeader>
                        <TableBody>
                            {data ? (
                                rows.length ? (
                                    rows.map(row => (
                                        <RowNameProvider
                                            key={row.id}
                                            value={rowName(row.original)}
                                        >
                                            <TableRow
                                                data-state={
                                                    row.getIsSelected()
                                                        ? 'selected'
                                                        : undefined
                                                }
                                            >
                                                {row
                                                    .getVisibleCells()
                                                    .map(cell => (
                                                        <TableCell
                                                            key={cell.id}
                                                            style={{
                                                                ...getCommonPinningStyles(
                                                                    {
                                                                        column: cell.column,
                                                                    }
                                                                ),
                                                                textAlign:
                                                                    cell.column
                                                                        .columnDef
                                                                        .meta
                                                                        ?.align ??
                                                                    'left',
                                                            }}
                                                        >
                                                            {flexRender(
                                                                cell.column
                                                                    .columnDef
                                                                    .cell,
                                                                cell.getContext()
                                                            )}
                                                        </TableCell>
                                                    ))}
                                            </TableRow>
                                        </RowNameProvider>
                                    ))
                                ) : (
                                    <TableRow>
                                        <TableCell
                                            colSpan={resolvedColumns.length}
                                            className='p-0'
                                        >
                                            {noRowsContent ?? (
                                                <div className='text-muted-foreground flex h-24 items-center justify-center text-center'>
                                                    <Trans>No results</Trans>
                                                </div>
                                            )}
                                        </TableCell>
                                    </TableRow>
                                )
                            ) : (
                                Array.from({ length: placeholders }).map(
                                    (_, i) => (
                                        <TableRow key={i}>
                                            {visibleColumns.map(
                                                (col, index) => (
                                                    <TableCell
                                                        key={col.id}
                                                        style={{
                                                            width: columnWidths?.[
                                                                index
                                                            ],
                                                        }}
                                                    >
                                                        <Skeleton
                                                            className='h-5'
                                                            style={{
                                                                width: columnWidths
                                                                    ? '100%'
                                                                    : (col
                                                                          .columnDef
                                                                          .meta
                                                                          ?.skeletonWidth ??
                                                                      '100%'),
                                                            }}
                                                        />
                                                    </TableCell>
                                                )
                                            )}
                                        </TableRow>
                                    )
                                )
                            )}
                        </TableBody>
                    </Table>
                </div>
                {/* The phone layout: the same tray, one row per record in the
                    white card, divided by hairlines like the table's rows. */}
                {mobileRow &&
                    (noRowsContent ? (
                        <CardContent className='@md:hidden'>
                            {noRowsContent}
                        </CardContent>
                    ) : (
                        <CardContent
                            variant={'rows'}
                            role='list'
                            onClick={openRow}
                            className={cn(
                                '@md:hidden',
                                pressedRow,
                                '[&>[data-slot=item]]:rounded-none [&>[data-slot=item]]:bg-transparent'
                            )}
                        >
                            {data ? (
                                rows.length ? (
                                    rows.map(row => (
                                        <RowNameProvider
                                            key={row.id}
                                            value={rowName(row.original)}
                                        >
                                            {mobileRow(row)}
                                        </RowNameProvider>
                                    ))
                                ) : (
                                    <Item
                                        size={'sm'}
                                        className='text-muted-foreground justify-center'
                                    >
                                        <Trans>No results</Trans>
                                    </Item>
                                )
                            ) : (
                                Array.from({ length: placeholders }).map(
                                    (_, i) => (
                                        <Item
                                            key={i}
                                            size={'sm'}
                                            style={{ height: phoneRow }}
                                        >
                                            <Skeleton className='h-10 w-full' />
                                        </Item>
                                    )
                                )
                            )}
                        </CardContent>
                    ))}
                {paginated && (
                    // While it loads, only the place of what it had last time.
                    <div
                        inert={!data}
                        className={cn('empty:hidden', !data && 'invisible')}
                    >
                        <DataTablePagination
                            table={table}
                            total={data ? total : (remembered ?? 0)}
                            perPageOptions={perPageOptions}
                            showPerPageOptions={showPerPageOptions}
                        />
                    </div>
                )}
            </Card>
        </div>
    )
}

export default DataTable
