import { Trans } from '@lingui/react/macro'
import {
    Link,
    type LinkProps,
    Outlet,
    useMatchRoute,
} from '@tanstack/react-router'

import { Tabs, TabsList, TabsTrigger } from '@/components/ui/Tabs'

interface Props {
    /** Where each tab goes: the panel's Policies page, or a node's. */
    backups: LinkProps
    firewall: LinkProps
}

/**
 * Backups and Firewall, the two kinds of policy, as tabs that are links: each
 * is a route of its own, so a tab can be linked to and the browser's back
 * button moves between them. The open one renders under the tabs, in the only
 * part of the page that animates when the tab changes (lib/view-transitions.ts).
 */
const PolicyTabs = ({ backups, firewall }: Props) => {
    const matchRoute = useMatchRoute()
    const value = matchRoute({ ...firewall, fuzzy: true } as never)
        ? 'firewall'
        : 'backups'

    return (
        <>
            <Tabs value={value}>
                <TabsList>
                    <TabsTrigger
                        value={'backups'}
                        render={<Link {...backups} />}
                    >
                        <Trans>Backups</Trans>
                    </TabsTrigger>
                    <TabsTrigger
                        value={'firewall'}
                        render={<Link {...firewall} />}
                    >
                        <Trans>Firewall</Trans>
                    </TabsTrigger>
                </TabsList>
            </Tabs>
            <div data-vt-tab-panel className={'flex min-w-0 flex-col gap-5'}>
                <Outlet />
            </div>
        </>
    )
}

export default PolicyTabs
