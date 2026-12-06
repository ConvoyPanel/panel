import { serverQueries } from '@/features/servers/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/_dashboard/')({
    loader: ({ location }) => {
        // The page's own first request: page 1 at the default size, no name.
        if (isBareList(location)) {
            prefetch(serverQueries.list({ page: 1, perPage: 20 }))
        }
    },
})
