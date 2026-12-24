import PolicyTabs from '@/features/policies/components/PolicyTabs.tsx'
import { Trans } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Heading } from '@/components/ui/Typography'

/** Backup and firewall policies on one page, a tab each (Policies board). */
const Policies = () => (
    <>
        <Heading>
            <Trans>Policies</Trans>
        </Heading>
        <PolicyTabs
            backups={{ to: '/admin/policies/backups' }}
            firewall={{ to: '/admin/policies/firewall' }}
        />
    </>
)

export const Route = createLazyFileRoute('/_app/admin/_dashboard/policies')({
    component: Policies,
})
