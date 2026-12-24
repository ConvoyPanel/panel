import { nodeQueries } from '@/features/nodes/api.ts'
import NodeGuestController from '@/wayfinder/actions/App/Http/Controllers/Admin/Nodes/NodeGuestController'
import { queryOptions } from '@tanstack/react-query'

import { type DataResponse, apiFetch } from '@/lib/api'
import { pollUntilNotFound } from '@/lib/query-client.ts'

type NodeGuests = App.Data.Node.NodeGuestsData

const guestsRoute = NodeGuestController['/api/admin/nodes/{node}/guests']

/** Where the node's VMs and Convoy's servers don't match, as of the last poll. */
export const nodeGuestsQuery = (nodeId: number) =>
    queryOptions({
        queryKey: [...nodeQueries.details(), nodeId, 'guests'] as const,
        queryFn: async (): Promise<NodeGuests> => {
            const { data } = await apiFetch<
                DataResponse<
                    Omit<NodeGuests, 'missing'> & {
                        missing: { data: NodeGuests['missing'] }
                    }
                >
            >(guestsRoute(nodeId))

            return { ...data, missing: data.missing.data }
        },
        refetchInterval: pollUntilNotFound(60_000),
    })
