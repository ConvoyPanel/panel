import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute(
    '/_app/admin/nodes/$nodeId/policies/backups'
)({
    staticData: {
        title: msg`Backups`,
    },
})
