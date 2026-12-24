import { SortingState, Updater } from '@tanstack/react-table'
import { parseAsString, useQueryState } from 'nuqs'
import { useEffect, useMemo } from 'react'

/** The API's `sort`: a column, with a leading `-` for descending. */
export const sortToken = ([first]: SortingState): string | undefined =>
    first && `${first.desc ? '-' : ''}${first.id}`

/**
 * A list's sort, kept in the URL as one token: `?sort=name`, or `-name` for
 * descending. No token is the list's own order.
 *
 * `key` names the search param. Two lists on one page each need their own.
 *
 * `columns` are the ones the API sorts by. An old link can name another, which
 * the API would refuse, so that one is dropped from the URL. `DataTable` does
 * the same from its own columns, so lists that use it leave this out.
 */
const useUrlSort = (key = 'sort', columns?: readonly string[]) => {
    const [token, setSort] = useQueryState(key, parseAsString.withDefault(''))

    const isKnown =
        !token || !columns || columns.includes(token.replace(/^-/, ''))
    const sort = isKnown ? token : ''

    useEffect(() => {
        if (!isKnown) void setSort(null)
    }, [isKnown, setSort])

    const sorting: SortingState = useMemo(() => {
        if (!sort) return []
        const desc = sort.startsWith('-')
        return [{ id: desc ? sort.slice(1) : sort, desc }]
    }, [sort])

    const setSorting = (updater: Updater<SortingState>) => {
        const next = typeof updater === 'function' ? updater(sorting) : updater
        void setSort(sortToken(next) ?? null)
    }

    return { sort, sorting, setSorting }
}

export default useUrlSort
