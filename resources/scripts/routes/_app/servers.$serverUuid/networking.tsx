import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/_app/servers/$serverUuid/networking')({
    staticData: {
        title: msg`Networking`,
    },
})
