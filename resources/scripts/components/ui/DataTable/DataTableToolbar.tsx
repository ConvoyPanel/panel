import { DataTableFilterField } from '@/types/data-table.ts'
import { cn } from '@/utils'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconX } from '@tabler/icons-react'
import { Column, Table } from '@tanstack/react-table'
import { ReactNode } from 'react'

import { Button } from '@/components/ui/Button'
import { SearchInput } from '@/components/ui/Input'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

import DataTableFacetedFilter from './DataTableFacetedFilter.tsx'
import DataTableSearchFilter from './DataTableSearchFilter.tsx'

interface DataTableToolbarProps<TData> {
    table: Table<TData>
    filterFields?: DataTableFilterField<TData>[]
    searchable?: boolean
    searchPlaceholder?: string
    isSearching?: boolean
    rightActions?: ReactNode
    mobileAction?: ReactNode
}

/** The All segment's value. It clears the filter rather than being sent. */
const ALL = '__all__'

/**
 * A filter as a segmented control: All, then one segment per value, each with
 * its count when there is one (Servers board). One value at a time; a URL
 * that carries several (a hand-edited link) shows no segment picked until one
 * is chosen.
 */
const SegmentedFilter = <TData,>({
    column,
    field,
}: {
    column: Column<TData>
    field: DataTableFilterField<TData>
}) => {
    const selected = (column.getFilterValue() as string[] | undefined) ?? []
    const value =
        selected.length === 0 ? ALL : selected.length === 1 ? selected[0]! : ''

    return (
        // Scrolls sideways on a phone rather than pushing the page wider, its
        // edges fading where there is more; clip-slack leaves room for the
        // focus ring inside the scroll box.
        <div className='clip-slack no-scrollbar scroll-fade-x max-w-full overflow-x-auto overflow-y-hidden'>
            <SegmentedControl
                value={value}
                onValueChange={next =>
                    column.setFilterValue(next === ALL ? undefined : [next])
                }
                aria-label={field.label}
                className='max-w-none'
            >
                <SegmentedControlItem value={ALL} count={field.count}>
                    <Trans>All</Trans>
                </SegmentedControlItem>
                {(field.options ?? []).map(option => (
                    <SegmentedControlItem
                        key={option.value}
                        value={option.value}
                        count={option.count}
                    >
                        {option.label}
                    </SegmentedControlItem>
                ))}
            </SegmentedControl>
        </div>
    )
}

const ToolbarFilter = <TData,>({
    column,
    field,
}: {
    column: Column<TData>
    field: DataTableFilterField<TData>
}) =>
    field.variant === 'segmented' ? (
        <SegmentedFilter column={column} field={field} />
    ) : field.search ? (
        <DataTableSearchFilter
            column={column}
            title={field.label}
            search={field.search}
        />
    ) : (
        <DataTableFacetedFilter
            column={column}
            title={field.label}
            options={field.options ?? []}
        />
    )

/**
 * The row above a DataTable, in `PageToolbar`'s shape: the 34px search, then
 * the filters, on the left; actions on the right (Servers and Nodes boards).
 */
const DataTableToolbar = <TData,>({
    table,
    filterFields = [],
    searchable,
    searchPlaceholder,
    isSearching,
    rightActions,
    mobileAction,
}: DataTableToolbarProps<TData>) => {
    const { t } = useLingui()
    const reset = () => {
        table.resetColumnFilters()
        table.setGlobalFilter('')
    }

    // A segmented filter has its own way back (All), so Reset appears only for
    // the search and the faceted filters.
    const isFiltered =
        !!table.getState().globalFilter ||
        table
            .getState()
            .columnFilters.some(
                filter =>
                    filterFields.find(field => field.id === filter.id)
                        ?.variant !== 'segmented'
            )

    // Its place is kept while there is nothing to reset, right after the last
    // filter: one that came with the first letter of a search could wrap the
    // row and push the table down.
    const resetButton = (className: string | false) => (
        <Button
            variant='ghost'
            size='icon'
            title={t`Reset`}
            aria-label={t`Reset`}
            className={cn('text-muted-foreground shrink-0', className)}
            onClick={reset}
        >
            <IconX />
        </Button>
    )

    const filters = filterFields.filter(field => table.getColumn(field.id))

    return (
        <div className='flex flex-wrap items-start gap-3'>
            {/* PageToolbar's filter group: a row of its own on a phone. */}
            <div className='flex min-w-0 flex-1 flex-wrap items-center gap-3 empty:hidden max-sm:basis-full'>
                {searchable && (
                    <div className='flex w-full gap-3 sm:contents'>
                        <SearchInput
                            value={table.getState().globalFilter ?? ''}
                            onChange={e =>
                                table.setGlobalFilter(e.target.value)
                            }
                            placeholder={searchPlaceholder}
                            loading={isSearching}
                            className='w-full sm:w-auto sm:max-w-[260px] sm:shrink-0 sm:grow sm:basis-[200px]'
                        />
                        {filters.length === 0 &&
                            isFiltered &&
                            resetButton('sm:hidden')}
                        {mobileAction && (
                            <div className='empty:hidden sm:hidden'>
                                {mobileAction}
                            </div>
                        )}
                    </div>
                )}
                {filters.map((field, index) => (
                    // A box round each, not only the last: filters can come
                    // later, and one that moved into a box would close.
                    <div
                        key={field.id}
                        className='flex max-w-full min-w-0 items-center gap-1'
                    >
                        <ToolbarFilter
                            column={table.getColumn(field.id)!}
                            field={field}
                        />
                        {index === filters.length - 1 &&
                            resetButton(!isFiltered && 'invisible')}
                    </div>
                ))}
                {filters.length === 0 &&
                    searchable &&
                    resetButton(
                        cn('max-sm:hidden', !isFiltered && 'invisible')
                    )}
            </div>
            {rightActions && (
                <div
                    className={cn(
                        'ml-auto flex flex-wrap items-center justify-end gap-2 empty:hidden',
                        mobileAction && 'max-sm:hidden'
                    )}
                >
                    {rightActions}
                </div>
            )}
        </div>
    )
}

export default DataTableToolbar
