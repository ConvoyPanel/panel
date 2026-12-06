import { FetchQueryOptions } from '@tanstack/react-query'

import { queryClient } from '@/lib/query-client.ts'

// Any query: the loaders below pass options of unrelated data types together.
type AnyQueryOptions = FetchQueryOptions<any, any, any, any>

/**
 * Starts a page's first queries from its route `loader` without waiting for
 * them, so the navigation is never held up by its data.
 *
 * The router preloads a route when a link to it is hovered, focused or touched
 * (`defaultPreload: 'intent'` in app.tsx), and runs the loader again on the
 * click. So the request is usually back, or at least on its way, by the time
 * the page mounts and asks for the same key. Fresh data is not fetched again:
 * `prefetchQuery` honours the query's `staleTime`.
 *
 * Pass the same query options the page's own hooks use. A key that differs is
 * a wasted request and the page loads as if this were not here.
 */
export const prefetch = (...queries: AnyQueryOptions[]) => {
    for (const query of queries) {
        void queryClient.prefetchQuery(query)
    }
}

/**
 * A list opened with no search params: first page, no search, sort or filter.
 * That is the only state `initialTableParams` describes, so a loader checks
 * this before prefetching a table.
 */
export const isBareList = (location: { searchStr: string }) =>
    location.searchStr === ''
