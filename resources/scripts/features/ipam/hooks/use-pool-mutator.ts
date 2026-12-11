import { addressBlockGroupQueries } from '@/features/ipam/api.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { Mutator } from '@/types/query.ts'
import { type QueryKey, useQueryClient } from '@tanstack/react-query'

/**
 * A {@link Mutator} for one of a pool's lists, its blocks or its nodes, that
 * also refetches the pool itself. The pool's record carries the block and node
 * counts on its tabs and the capacity on its card, and adding or removing a
 * block or a node changes them.
 */
const usePoolMutator = <T>(listKey: QueryKey): Mutator<T> => {
    const queryClient = useQueryClient()
    const mutateList = useQueryMutator<T>(listKey)

    return async (updater, revalidate) => {
        await mutateList(updater, revalidate)
        await queryClient.invalidateQueries({
            queryKey: addressBlockGroupQueries.all(),
        })
    }
}

export default usePoolMutator
