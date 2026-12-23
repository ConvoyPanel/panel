import { SortingState, Updater } from '@tanstack/react-table'
import { parseAsString, useQueryState } from 'nuqs'
import { useMemo } from 'react'

/** The API's `sort`: a column, with a leading `-` for descending. */
export const sortToken = ([first]: SortingState): string | undefined =>
    first && `${first.desc ? '-' : ''}${first.id}`

/**
 * A list's sort, kept in the URL as one token: `?sort=name`, or `-name` for
 * descending. No token is the list's own order.
 *
 * `key` names the search param. Two lists on one page each need their own.
 */
const useUrlSort = (key = 'sort') => {
    const [sort, setSort] = useQueryState(key, parseAsString.withDefault(''))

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
