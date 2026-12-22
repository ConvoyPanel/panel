import OAuthConnectionsCard from '@/features/users/components/Security/OAuthConnectionsCard.tsx'
import PasskeysCard from '@/features/users/components/Security/PasskeysCard.tsx'
import SSHKeysCard from '@/features/users/components/Security/SSHKeysCard.tsx'
import SessionsCard from '@/features/users/components/Security/SessionsCard.tsx'
import TwoFactorCard from '@/features/users/components/Security/TwoFactorCard.tsx'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Heading } from '@/components/ui/Typography'

/**
 * The account's own Security page, minus everything that mints a credential:
 * an admin can see what can sign in as this account and take any of it away,
 * but cannot add to it. One column at the settings width.
 */
const UserSecurity = () => {
    const { userId } = Route.useParams()
    const numericUserId = Number(userId)

    return (
        <div className={'mx-auto flex w-full max-w-180 flex-col gap-5'}>
            <Heading>
                <Trans>Security</Trans>
            </Heading>
            <SessionsCard userId={numericUserId} />
            <TwoFactorCard userId={numericUserId} />
            <PasskeysCard userId={numericUserId} />
            <SSHKeysCard userId={numericUserId} />
            <OAuthConnectionsCard userId={numericUserId} />
        </div>
    )
}

export const Route = createLazyFileRoute('/_app/admin/users/$userId/security')({
    component: UserSecurity,
})
