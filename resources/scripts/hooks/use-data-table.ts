import useUrlSort from '@/hooks/use-url-sort.ts'
import { QueryBuilderParams } from '@/utils/http.ts'
import { useDebouncedValue } from '@mantine/hooks'
import {
    ColumnFiltersState,
    RowSelectionState,
    Updater,
    VisibilityState,
} from '@tanstack/react-table'
import {
    parseAsArrayOf,
    parseAsInteger,
    parseAsString,
    useQueryState,
    useQueryStates,
} from 'nuqs'
import { useEffect, useMemo, useRef, useState } from 'react'

/** How long after the last key a list searches. */
export const SEARCH_DELAY_MS = 150

interface UseDataTableOptions {
    /** Rows per page before the user changes it. @default 20 */
    defaultPerPage?: number
    /**
     * Filter key the search box maps to. Most lists use the catch-all `'*'`;
     * some (e.g. addresses) search a specific column. @default '*'
     */
    searchKey?: string
    /**
     * Column filters kept in the URL as `?<id>=a,b` instead of local state, so
     * a link can open the list already filtered. @default []
     */
    urlFilters?: string[]
    /**
     * Goes before the search params the search, page and sort are kept in:
     * `nodes` makes them `nodesPage`, `nodesSort`. A page with two tables gives
     * one of them its own, or paging either would page both.
     */
    urlPrefix?: string
}

/**
 * `useDataTable().queryParams` for a list opened with no search params: what a
 * route `loader` passes to the list query to start it before the page mounts
 * (lib/prefetch.ts). It has to stay the same shape as `queryParams` below, or
 * the prefetched key is not the one the page asks for.
 */
export const initialTableParams = ({
    defaultPerPage = 20,
    searchKey = '*',
}: Pick<
    UseDataTableOptions,
    'defaultPerPage' | 'searchKey'
> = {}): QueryBuilderParams => ({
    page: 1,
    perPage: defaultPerPage,
    filters: { [searchKey]: '' },
    sorts: {},
})

/**
 * Single source of truth for a server-driven `DataTable` (fetch-explicit model).
 *
 * Owns pagination/search/sort state in the URL (via `nuqs`) plus local
 * selection/visibility/column-filter state, and derives:
 *  - `queryParams` — a `QueryBuilderParams` object to feed the page's own query
 *    hook (page, perPage, `filter[*]` search + per-column filters, sort).
 *  - `tableProps` — the controllable state bundle to spread into `<DataTable>`.
 *
 * Changing search / perPage / sort / filters resets to page 1. The selection
 * holds until the search or a filter changes which rows there are.
 */
const useDataTable = ({
    defaultPerPage = 20,
    searchKey = '*',
    urlFilters = [],
    urlPrefix = '',
}: UseDataTableOptions = {}) => {
    const urlKey = (name: string) =>
        urlPrefix
            ? `${urlPrefix}${name[0].toUpperCase()}${name.slice(1)}`
            : name
    const [query, setQuery] = useQueryState(urlKey('query'), {
        defaultValue: '',
    })
    const [debouncedQuery] = useDebouncedValue(query, SEARCH_DELAY_MS)
    const [page, setPage] = useQueryState(
        urlKey('page'),
        parseAsInteger.withDefault(1)
    )
    const [perPage, setPerPage] = useQueryState(
        urlKey('perPage'),
        parseAsInteger.withDefault(defaultPerPage)
    )
    const { sort, sorting, setSorting } = useUrlSort(urlKey('sort'))

    // Keyed on the joined ids so a caller passing an array literal does not
    // rebuild the parsers every render.
    const urlFilterKey = urlFilters.join(',')
    const urlFilterParsers = useMemo(
        () =>
            Object.fromEntries(
                urlFilterKey
                    .split(',')
                    .filter(Boolean)
                    .map(id => [
                        id,
                        parseAsArrayOf(parseAsString).withDefault([]),
                    ])
            ),
        [urlFilterKey]
    )
    const [urlFilterValues, setUrlFilterValues] =
        useQueryStates(urlFilterParsers)
    const [localFilters, setLocalFilters] = useState<ColumnFiltersState>([])

    const columnFilters = useMemo<ColumnFiltersState>(
        () => [
            ...localFilters,
            ...Object.entries(urlFilterValues)
                .filter(([, value]) => value.length > 0)
                .map(([id, value]) => ({ id, value })),
        ],
        [localFilters, urlFilterValues]
    )

    const setColumnFilters = (updater: Updater<ColumnFiltersState>) => {
        const next =
            typeof updater === 'function' ? updater(columnFilters) : updater
        setLocalFilters(next.filter(entry => !(entry.id in urlFilterParsers)))
        void setUrlFilterValues(
            Object.fromEntries(
                Object.keys(urlFilterParsers).map(id => {
                    const value = next.find(entry => entry.id === id)?.value
                    return [
                        id,
                        Array.isArray(value) && value.length
                            ? (value as string[])
                            : null,
                    ]
                })
            )
        )
    }
    const [rowSelection, setRowSelection] = useState<RowSelectionState>({})
    const [columnVisibility, setColumnVisibility] = useState<VisibilityState>(
        {}
    )

    // Back to the first page whenever the result set changes shape, and no
    // selection of rows that a new search or filter leaves out.
    // Filters compare by value: the URL-backed ones come back as a new object
    // whenever the URL changes, including on a page change.
    const filterKey = JSON.stringify(columnFilters)
    const prev = useRef({ debouncedQuery, perPage, sort, filterKey })
    useEffect(() => {
        const p = prev.current
        if (
            p.debouncedQuery !== debouncedQuery ||
            p.perPage !== perPage ||
            p.sort !== sort ||
            p.filterKey !== filterKey
        ) {
            void setPage(1)
        }
        if (p.debouncedQuery !== debouncedQuery || p.filterKey !== filterKey) {
            setRowSelection({})
        }
        prev.current = { debouncedQuery, perPage, sort, filterKey }
    }, [debouncedQuery, perPage, sort, filterKey, setPage])

    const filters = useMemo(() => {
        const result: NonNullable<QueryBuilderParams['filters']> = {
            [searchKey]: debouncedQuery,
        }
        for (const { id, value } of columnFilters) {
            if (Array.isArray(value)) {
                if (value.length) result[id] = value as string[]
            } else if (value != null && value !== '') {
                result[id] = value as string
            }
        }
        return result
    }, [debouncedQuery, columnFilters, searchKey])

    const sorts = useMemo<NonNullable<QueryBuilderParams['sorts']>>(() => {
        const first = sorting[0]
        return first ? { [first.id]: first.desc ? 'desc' : 'asc' } : {}
    }, [sorting])

    const queryParams: QueryBuilderParams = {
        page,
        perPage,
        filters,
        sorts,
    }

    const tableProps = {
        query,
        setQuery,
        isSearchPending: query !== debouncedQuery,
        page,
        setPage,
        perPage,
        setPerPage,
        sorting,
        setSorting,
        columnFilters,
        setColumnFilters,
        rowSelection,
        setRowSelection,
        columnVisibility,
        setColumnVisibility,
    }

    return { queryParams, tableProps }
}

export default useDataTable
