import { relayQueries } from '@/features/anchors/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/relays')({
    loader: () => prefetch(relayQueries.list({ perPage: 100 })),
    staticData: {
        title: msg`Relays`,
        permission: 'anchors.read',
    },
})
