import { useNode } from '@/features/nodes/api.ts'
import { useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'

import { useFirewallPolicies } from '../api.ts'
import FirewallOffBanner from './FirewallOffBanner.tsx'
import FirewallPolicyDialog, {
    type FirewallPolicyDialogTarget,
} from './FirewallPolicyDialog.tsx'
import FirewallPolicyTable from './FirewallPolicyTable.tsx'

/**
 * The Firewall tab of Policies, on the panel's page or a node's. On a node's,
 * only the policies that cover it, with the panel-wide ones read-only.
 */
const FirewallPolicies = ({ nodeId }: { nodeId?: number }) => {
    const { t } = useLingui()
    const { data: node } = useNode(nodeId ?? null)
    const { data, isLoading, isError, refetch } = useFirewallPolicies(nodeId)
    const [target, setTarget] = useState<FirewallPolicyDialogTarget | null>(
        null
    )

    const policies = data?.policies

    const addButton = (
        <Button
            onClick={() =>
                setTarget(
                    nodeId
                        ? { mode: 'new', nodeTags: node?.tags ?? [] }
                        : { mode: 'new' }
                )
            }
        >
            <IconPlus className='size-4' /> {t`New policy`}
        </Button>
    )

    const dialog = (
        <FirewallPolicyDialog target={target} close={() => setTarget(null)} />
    )

    if (policies && policies.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    illustration='shield'
                    title={t`No firewall policies`}
                    description={
                        nodeId
                            ? t`Add firewall rules to every server on this node that clients can’t remove.`
                            : t`Add firewall rules to servers that clients can’t remove.`
                    }
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    // Tagged policies first: Proxmox checks them before the panel-wide ones.
    const sorted = policies && [
        ...policies.filter(policy => !policy.appliesToAllNodes),
        ...policies.filter(policy => policy.appliesToAllNodes),
    ]

    return (
        <>
            <PageToolbar actions={addButton} />
            {data && data.unenforced.length > 0 && (
                <FirewallOffBanner clusters={data.unenforced} />
            )}
            {isError && !policies ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading || !sorted ? (
                <Skeleton className='rounded-tray h-48' />
            ) : (
                <Card>
                    <FirewallPolicyTable
                        policies={sorted}
                        onEdit={policy => setTarget({ mode: 'edit', policy })}
                        readOnly={
                            nodeId
                                ? policy => policy.appliesToAllNodes
                                : undefined
                        }
                    />
                </Card>
            )}
            {dialog}
        </>
    )
}

export default FirewallPolicies
