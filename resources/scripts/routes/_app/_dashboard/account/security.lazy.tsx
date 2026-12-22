import ApiKeysCard from '@/features/account/components/ApiKeysCard.tsx'
import AuthenticationCard from '@/features/account/components/AuthenticationCard.tsx'
import KeychainCard from '@/features/account/components/KeychainCard.tsx'
import OAuthConnectionsCard from '@/features/account/components/OAuthConnectionsCard.tsx'
import SessionListCard from '@/features/account/components/SessionListCard.tsx'
import { oauthErrorMessage } from '@/features/auth/oauth.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useEffect } from 'react'

import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const Security = () => {
    const { t } = useLingui()
    const { oauth_linked: oauthLinked, oauth_error: oauthError } =
        Route.useSearch()
    const navigate = Route.useNavigate()

    useEffect(() => {
        if (!oauthLinked && !oauthError) return

        if (oauthError) {
            toast.add({ title: oauthErrorMessage(oauthError), type: 'error' })
        } else if (oauthLinked) {
            toast.add({ title: t`Provider connected`, type: 'success' })
        }

        // Strip the one-shot params so a refresh doesn't re-toast.
        void navigate({ to: '/account/security', search: {}, replace: true })
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [oauthLinked, oauthError])

    return (
        // One column at the settings width (Settings board): how this
        // account signs in first, then what it has handed out.
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Security</Trans>
            </Heading>
            <AuthenticationCard />
            <OAuthConnectionsCard />
            <SessionListCard />
            <KeychainCard />
            <ApiKeysCard />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/_dashboard/account/security')({
    component: Security,
})
