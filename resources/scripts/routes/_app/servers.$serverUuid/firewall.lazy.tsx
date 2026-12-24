import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import { useServer } from '@/features/servers/detail/api.ts'
import {
    useFirewallLog,
    useFirewallOptions,
    useFirewallPolicies,
    useFirewallRules,
} from '@/features/servers/firewall/api.ts'
import FirewallLedger from '@/features/servers/firewall/components/FirewallLedger.tsx'
import FirewallLogCard, {
    PAGE_SIZE,
} from '@/features/servers/firewall/components/FirewallLogCard.tsx'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Badge } from '@/components/ui/Badge.tsx'
import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerFirewall = () => {
    const { serverUuid } = Route.useParams()
    const { data: server } = useServer()
    const canEdit = !!server?.permissions.includes('firewall.update')
    const optionsQuery = useFirewallOptions(serverUuid)
    const options = optionsQuery.data

    // How tall the ledger gets isn't known before its rules are here, and it
    // would push the log down. So the log comes after it, already asked for.
    const hasLedger = [
        optionsQuery,
        useFirewallRules(serverUuid),
        useFirewallPolicies(serverUuid),
    ].every(query => query.data || query.isError)
    useFirewallLog(serverUuid, 0, PAGE_SIZE)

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
            <ServerNotices />

            <div className={'flex flex-col gap-4'}>
                <FirewallLedger uuid={serverUuid} canEdit={canEdit} />
                {hasLedger && (
                    <FirewallLogCard uuid={serverUuid} canEdit={canEdit} />
                )}
            </div>
        </>
    )
}

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/firewall')({
    component: ServerFirewall,
    // @ts-ignore
    meta: () => [{ title: t`Firewall` }],
})
