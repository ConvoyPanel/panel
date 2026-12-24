import { serverPresetQueries } from '@/features/servers/presets/api.ts'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute(
    '/_app/admin/_dashboard/server-presets/create'
)({
    staticData: {
        title: msg`New preset`,
        permission: 'servers.manage',
    },
    // The preset to start from, for Duplicate.
    validateSearch: z.object({ from: z.string().optional().catch(undefined) }),
    loader: () => prefetch(serverPresetQueries.list()),
})
