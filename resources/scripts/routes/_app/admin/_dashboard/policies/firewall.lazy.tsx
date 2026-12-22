import FirewallPolicies from '@/features/firewall-policies/components/FirewallPolicies.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/policies/firewall'
)({
    component: () => <FirewallPolicies />,
})
