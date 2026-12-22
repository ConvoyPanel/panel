import FirewallPolicies from '@/features/firewall-policies/components/FirewallPolicies.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

const NodeFirewallPolicies = () => {
    const { nodeId } = Route.useParams()

    return <FirewallPolicies nodeId={Number(nodeId)} />
}

export const Route = createLazyFileRoute(
    '/_app/admin/nodes/$nodeId/policies/firewall'
)({
    component: NodeFirewallPolicies,
})
