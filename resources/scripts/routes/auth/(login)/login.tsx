import { msg } from '@lingui/core/macro'
import { createFileRoute } from '@tanstack/react-router'
import { z } from 'zod'

export const searchSchema = z.object({
    redirect: z.string().optional(),
    // Set by the OAuth callback when a federated sign-in fails, so the login page can surface why.
    oauth_error: z.string().optional(),
    // Set by the OAuth callback when the identity's email belongs to an account it isn't linked
    // to: the provider, and the account's email to sign in with. The sign-in links it.
    oauth_link: z.string().optional(),
    email: z.string().optional(),
    // Set when a sign-in link no longer works (SsoController), so the page can say why.
    link_error: z.string().optional(),
    // Set when a page found its sign-in had ended and sent the person here.
    // The address holds it as text.
    ended: z.union([z.boolean(), z.stringbool()]).optional().catch(undefined),
})

export const Route = createFileRoute('/auth/(login)/login')({
    validateSearch: searchSchema,
    staticData: {
        title: msg`Sign in`,
    },
})
