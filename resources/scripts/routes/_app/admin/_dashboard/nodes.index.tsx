import {
    nodeQueries,
    nodeTagsQuery,
    nodeUpdateCountsQuery,
} from '@/features/nodes/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/nodes/')({
    loader: ({ location }) => {
        if (isBareList(location))
            prefetch(
                nodeQueries.list(initialTableParams()),
                nodeTagsQuery,
                nodeUpdateCountsQuery
            )
    },
    // Declared so a link can open the list filtered. The list reads it through
    // nuqs as a comma-separated list.
    validateSearch: z.object({
        updates: z.string().optional(),
        // A tag can be all digits, which the router reads as a number.
        tags: z.coerce.string().optional(),
    }),
})
