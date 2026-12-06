import { serverPresetQueries } from '@/features/servers/presets/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/server-presets')({
    loader: () => prefetch(serverPresetQueries.list()),
    staticData: {
        title: 'Server presets',
    },
})
