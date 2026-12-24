import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute('/auth/(email)/confirm-email/$token')({
    staticData: {
        title: msg`Confirm email`,
    },
})
