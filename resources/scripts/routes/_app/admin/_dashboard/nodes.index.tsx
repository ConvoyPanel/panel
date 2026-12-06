import { nodeQueries, nodeTagsQuery } from '@/features/nodes/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/nodes/')({
    loader: ({ location }) => {
        if (isBareList(location))
            prefetch(nodeQueries.list(initialTableParams()), nodeTagsQuery)
    },
})
