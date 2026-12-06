import { relayQueries } from '@/features/anchors/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/relays')({
    loader: () => prefetch(relayQueries.list({ perPage: 100 })),
    staticData: {
        title: 'Relays',
    },
})
