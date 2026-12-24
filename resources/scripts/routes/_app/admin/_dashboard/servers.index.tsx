import { serverQueries } from '@/features/servers/admin/api.ts'
import { initialTableParams } from '@/hooks/use-data-table.ts'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

import { isBareList, prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/servers/')({
    loader: ({ location }) => {
        if (isBareList(location))
            prefetch(serverQueries.list(initialTableParams()))
    },
    // Declared so a link can open the list filtered. The list reads it through
    // nuqs as a comma-separated list of status tokens.
    validateSearch: z.object({
        status: z.string().optional(),
        // A tag can be all digits, which the router reads as a number.
        tags: z.coerce.string().optional(),
        // Ids. The router reads a single one as a number.
        node: z.coerce.string().optional(),
        owner: z.coerce.string().optional(),
    }),
})
