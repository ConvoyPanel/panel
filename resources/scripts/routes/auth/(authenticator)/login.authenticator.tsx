import { searchSchema } from '@/routes/auth/(login)/login.tsx'
import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'

export const Route = createFileRoute(
    '/auth/(authenticator)/login/authenticator'
)({
    validateSearch: searchSchema,
    staticData: {
        title: msg`Two-factor authentication`,
    },
})
