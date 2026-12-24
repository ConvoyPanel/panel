import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/users/$userId/servers')({
    staticData: {
        title: msg`Servers`,
        permission: 'servers.read',
    },
})
