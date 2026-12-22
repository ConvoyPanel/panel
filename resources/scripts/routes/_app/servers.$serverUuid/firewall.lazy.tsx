import { useServer } from '@/features/servers/detail/api.ts'
import { useFirewallOptions } from '@/features/servers/firewall/api.ts'
import FirewallLedger from '@/features/servers/firewall/components/FirewallLedger.tsx'
import FirewallLogCard from '@/features/servers/firewall/components/FirewallLogCard.tsx'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Badge } from '@/components/ui/Badge.tsx'
import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerFirewall = () => {
    const { serverUuid } = Route.useParams()
    const { data: server } = useServer()
    const canEdit = !!server?.permissions.includes('firewall.update')
    const { data: options } = useFirewallOptions(serverUuid)

    return (
        <>
            <div
                className={
                    'flex flex-wrap items-start justify-between gap-x-4 gap-y-2'
                }
            >
                <div className={'min-w-0'}>
                    <Heading>
                        <Trans>Firewall</Trans>
                    </Heading>
                </div>

                {options && !options.isEnabled && (
                    <Badge variant={'secondary'} className={'mt-1.5'}>
                        <Trans>Not enforced</Trans>
                    </Badge>
                )}
            </div>

            <div className={'flex flex-col gap-4'}>
                <FirewallLedger uuid={serverUuid} canEdit={canEdit} />
                <FirewallLogCard uuid={serverUuid} canEdit={canEdit} />
            </div>
        </>
    )
}

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/firewall')({
    component: ServerFirewall,
    // @ts-ignore
    meta: () => [{ title: t`Firewall` }],
})
