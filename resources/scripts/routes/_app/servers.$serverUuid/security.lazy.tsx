import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import HostKeysCard from '@/features/servers/security/components/HostKeysCard.tsx'
import PasswordCard from '@/features/servers/security/components/PasswordCard.tsx'
import SSHKeysCard from '@/features/servers/security/components/SSHKeysCard.tsx'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerSecurity = () => {
    const { serverUuid } = Route.useParams()

    return (
        <>
            <Heading>
                <Trans>Security</Trans>
            </Heading>
            <ServerNotices />
            <div className={'grid grid-cols-1 gap-2 @md:grid-cols-2 @md:gap-4'}>
                <SSHKeysCard uuid={serverUuid} />
                <PasswordCard uuid={serverUuid} />
                {/* Full width: a fingerprint is 50 characters of monospace. */}
                <div className={'@md:col-span-2'}>
                    <HostKeysCard uuid={serverUuid} />
                </div>
            </div>
        </>
    )
}

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/security')({
    component: ServerSecurity,
    // @ts-ignore
    meta: () => [{ title: t`Security` }],
})
