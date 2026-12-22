import PolicyTabs from '@/features/policies/components/PolicyTabs.tsx'
import { Trans } from '@lingui/react/macro'
import { Outlet, createLazyFileRoute } from '@tanstack/react-router'

import { Heading } from '@/components/ui/Typography'

/**
 * The policies that reach this node's servers, a tab per kind, like the
 * panel's Policies page (Node policies board).
 */
const NodePolicies = () => {
    const params = Route.useParams()

    return (
        <>
            <Heading>
                <Trans>Policies</Trans>
            </Heading>
            <PolicyTabs
                backups={{
                    to: '/admin/nodes/$nodeId/policies/backups',
                    params,
                }}
                firewall={{
                    to: '/admin/nodes/$nodeId/policies/firewall',
                    params,
                }}
            />
            <Outlet />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/policies')({
    component: NodePolicies,
})
