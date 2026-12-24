import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/admin/_dashboard/server-presets')({
    staticData: {
        title: msg`Server presets`,
        permission: 'servers.read',
    },
})
