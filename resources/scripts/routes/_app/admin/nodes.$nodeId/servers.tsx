import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/nodes/$nodeId/servers')({
    staticData: {
        title: msg`Servers`,
        permission: 'servers.read',
    },
})
