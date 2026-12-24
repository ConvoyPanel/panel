import { SEARCH_DELAY_MS } from '@/hooks/use-data-table.ts'
import { useDebouncedValue } from '@mantine/hooks'
import { parseAsInteger, useQueryState } from 'nuqs'

const usePagination = () => {
    const [query, setQuery] = useQueryState('query', { defaultValue: '' })
    const [debouncedQuery] = useDebouncedValue(query, SEARCH_DELAY_MS)
    const [page, setPage] = useQueryState('page', parseAsInteger.withDefault(1))
    const [perPage, setPerPage] = useQueryState(
        'perPage',
        parseAsInteger.withDefault(20)
    )

    return {
        query,
        debouncedQuery,
        setQuery,
        page,
        setPage,
        perPage,
        setPerPage,
    }
}

export default usePagination
