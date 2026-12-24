import { serverPresetQueries } from '@/features/servers/presets/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute(
    '/_app/admin/_dashboard/server-presets/$presetUuid'
)({
    // No title: the parent contributes "Server presets" to the breadcrumb, and
    // the preset's name is on the page heading.
    loader: () => prefetch(serverPresetQueries.list()),
    staticData: { permission: 'servers.manage' },
})
