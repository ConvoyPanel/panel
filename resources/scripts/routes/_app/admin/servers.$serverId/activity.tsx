import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/servers/$serverId/activity')({
    staticData: {
        title: msg`Activity`,
        permission: 'audit-logs.read',
    },
})
