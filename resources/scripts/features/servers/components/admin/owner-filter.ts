import { getUsers, userQueries } from '@/features/users/api.ts'
import type { Option } from '@/types/data-table.ts'
import { type UseQueryOptions, keepPreviousData } from '@tanstack/react-query'

const PER_PAGE = 20

/**
 * The users a list of servers can be filtered to: the ones who match, or with
 * nothing typed the picked ones and then those with the most servers.
 */
export const ownerFilterQuery = (
    query: string,
    picked: string[]
): UseQueryOptions<Option[]> => ({
    queryKey: [...userQueries.lists(), 'owner-filter', query, picked],
    queryFn: async () => {
        const [chosen, found] = await Promise.all([
            picked.length > 0
                ? getUsers({ perPage: 100, filters: { id: picked } })
                : null,
            getUsers({
                perPage: PER_PAGE,
                filters: { '*': query },
                sorts: { serversCount: 'desc' },
            }),
        ])
        const first = chosen?.items ?? []

        return [
            ...first,
            ...found.items.filter(
                user => !first.some(({ id }) => id === user.id)
            ),
        ].map(user => ({
            label: user.name,
            value: String(user.id),
            description: user.email,
            count: user.serversCount,
        }))
    },
    placeholderData: keepPreviousData,
})
