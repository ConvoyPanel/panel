import { PaginatedResult } from '@/utils/http.ts'
import type { UseQueryOptions } from '@tanstack/react-query'
import {
    ColumnFiltersState,
    OnChangeFn,
    Row,
    RowSelectionState,
    SortingState,
    TableOptions,
    VisibilityState,
} from '@tanstack/react-table'
import { ReactNode } from 'react'

export interface DataTableProps<TData> extends Omit<
    TableOptions<TData>,
    | 'data'
    | 'state'
    | 'pageCount'
    | 'getCoreRowModel'
    | 'manualFiltering'
    | 'manualPagination'
    | 'manualSorting'
> {
    data: TData[] | PaginatedResult<TData> | null | undefined

    /**
     * Defines filter fields for the table. Supports both dynamic faceted filters and search filters.
     * - Faceted filters are rendered when `options` are provided for a filter field.
     * - Otherwise, search filters are rendered.
     *
     * The indie filter field `value` represents the corresponding column name in the database table.
     * @default []
     * @type { label: string, value: keyof TData, placeholder?: string, options?: { label: string, value: string, icon?: React.ComponentType<{ className?: string }> }[] }[]
     * @example
     * ```ts
     * // Render a search filter
     * const filterFields = [
     *   { label: "Title", value: "title", placeholder: "Search titles" }
     * ];
     * // Render a faceted filter
     * const filterFields = [
     *   {
     *     label: "Status",
     *     value: "status",
     *     options: [
     *       { label: "Todo", value: "todo" },
     *       { label: "In Progress", value: "in-progress" },
     *     ]
     *   }
     * ];
     * ```
     */
    filterFields?: DataTableFilterField<TData>[]

    /** Gray rows while it loads the first time. Later ones have as many as came. */
    skeletonRows?: number
    /** Tells the tables of one page apart, to remember each one's shape. */
    listName?: string
    toolbar?: boolean
    searchable?: boolean
    /** The search box's placeholder, naming what it searches: "Search servers". @default 'Search' */
    searchPlaceholder?: string
    query?: string
    setQuery?: (query: string) => void
    /** The search box has text that hasn't been asked for yet (`useDataTable`). */
    isSearchPending?: boolean
    paginated?: boolean
    page?: number
    setPage?: (page: number) => void
    perPage?: number
    setPerPage?: (perPage: number) => void
    perPageOptions?: number[]
    showPerPageOptions?: boolean

    rightActions?: ReactNode
    /**
     * Takes the place of `rightActions` on a phone, beside the search instead
     * of on a row of its own: the same action as an icon button. Needs
     * `searchable`.
     */
    mobileAction?: ReactNode

    /**
     * An inline notice about the list (an `Alert`), drawn inside the tray
     * above the rows: "pve-fra-01 couldn't be reached". Notices sit in the
     * card they are about, never as a banner over the page.
     */
    notice?: ReactNode

    /**
     * Contextual empty state for a collection that holds no records at all.
     * When given, it replaces the whole table — toolbar, rows, and pagination
     * included — because searching and filtering nothing is meaningless. This
     * is where a primary onboarding/create action belongs.
     *
     * Without it the table falls back to the plain in-body "No results." row.
     */
    emptyState?: ReactNode

    /**
     * Empty state for a collection that has records but none matching the
     * active search/filters. Defaults to a shared no-results state offering to
     * clear the filters, so callers only pass this to override the copy.
     */
    filteredEmptyState?: ReactNode

    /**
     * Optional compact mobile representation for each row. Desktop keeps the
     * full table so sorting, column visibility, and pinned actions stay intact.
     */
    mobileRow?: (row: Row<TData>) => ReactNode

    /**
     * Opt-in per-column sorting state. When provided (e.g. from `useDataTable`),
     * sorting is controlled and — under `manualSorting` — flows to the server.
     */
    sorting?: SortingState
    setSorting?: OnChangeFn<SortingState>

    /** Controlled per-column filter state (faceted filters). */
    columnFilters?: ColumnFiltersState
    setColumnFilters?: OnChangeFn<ColumnFiltersState>

    /** Controlled row-selection state, used together with `enableRowSelection`. */
    rowSelection?: RowSelectionState
    setRowSelection?: OnChangeFn<RowSelectionState>

    /** Controlled column-visibility state (view options). */
    columnVisibility?: VisibilityState
    setColumnVisibility?: OnChangeFn<VisibilityState>

    /**
     * Opt-in row selection. When true, a checkbox column is prepended and rows
     * become selectable. The selection holds across pages.
     * @default false
     */
    enableRowSelection?: boolean

    /**
     * Render prop for bulk actions. Receives the currently-selected rows and is
     * rendered in a bulk action bar above the table while rows are selected.
     * Requires `enableRowSelection`. Rows picked on another page are as they
     * were when picked, so an action that changes them calls `clear` when it's
     * done.
     */
    bulkActions?: (rows: TData[], clear: () => void) => ReactNode

    /**
     * Reads every row the search and filters match, whatever its page. With it
     * the selection bar offers to select them all.
     */
    loadAllRows?: () => Promise<TData[]>

    /**
     * Dim the table body during background refetches (e.g. page transitions with
     * `keepPreviousData`). Pass `isPlaceholderData` from the query result.
     */
    isPlaceholderData?: boolean

    /**
     * Initial query failure state. Cached rows remain visible when a
     * background refetch fails; this only replaces an otherwise-empty table.
     */
    isError?: boolean

    /** Retry callback used by the default collection error state. */
    onRetry?: () => void

    /** Optional replacement for the default collection error state. */
    errorState?: ReactNode
}

export interface DataTableFilterField<TData> {
    /**
     * Sent as `filter[id]`. Must match a column id, which holds the filter
     * state, but need not be a field of the row: a status filter can match on
     * several fields at once.
     */
    id: Extract<keyof TData, string> | (string & {})
    label: string
    placeholder?: string
    options?: Option[]
    /**
     * In place of `options`, for more values than a list can hold, such as
     * every user: asks for the ones that match what was typed. With nothing
     * typed it's also given the picked values, whose labels it has to find.
     */
    search?: (query: string, picked: string[]) => UseQueryOptions<Option[]>
    /**
     * `faceted` (the default) is a secondary button opening a multi-select
     * list. `segmented` is a segmented control for a few mutually exclusive
     * values, with an All segment first (the Servers board's status filter);
     * each option's `count` follows its label.
     */
    variant?: 'faceted' | 'segmented'
    /** The All segment's count, for `segmented`. */
    count?: number
}

export interface Option {
    label: string
    value: string
    /** Under the label, when labels alone can be the same. */
    description?: string
    icon?: React.ComponentType<{ className?: string }>
    /** Records with this value. Without it a faceted filter counts the loaded page. */
    count?: number
}
