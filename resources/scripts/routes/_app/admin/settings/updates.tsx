import { updateQueries } from '@/features/updates/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'

export const Route = createFileRoute('/_app/admin/settings/updates')({
    loader: () => queryClient.ensureQueryData(updateQueries.status()),
    staticData: {
        title: msg`Updates`,
    },
})
