import Can from '@/features/auth/components/Can.tsx'
import { useNode } from '@/features/nodes/api.ts'
import { targetKind } from '@/features/policies/target.ts'
import { useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import PageToolbar from '@/components/ui/PageToolbar'

import { useFirewallPolicies } from '../api.ts'
import FirewallOffNotice from './FirewallOffNotice.tsx'
import FirewallPolicyDialog, {
    type FirewallPolicyDialogTarget,
} from './FirewallPolicyDialog.tsx'
import FirewallPolicyTable from './FirewallPolicyTable.tsx'

/**
 * The Firewall tab of Policies, on the panel's page or a node's. On a node's,
 * only the policies that reach it, with those not aimed at nodes read-only.
 */
const FirewallPolicies = ({ nodeId }: { nodeId?: number }) => {
    const { t } = useLingui()
    const { data: node } = useNode(nodeId ?? null)
    const { data, isError, refetch } = useFirewallPolicies(nodeId)
    const [target, setTarget] = useState<FirewallPolicyDialogTarget | null>(
        null
    )

    const policies = data?.policies

    const addButton = (
        <Can permission='servers.manage'>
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
        </Can>
    )

    const dialog = (
        <FirewallPolicyDialog target={target} close={() => setTarget(null)} />
    )

    return (
        <ListPage
            count={policies?.length}
            isLoading={!policies && !isError}
            empty={{
                permission: 'servers.manage',
                illustration: 'shield',
                title: t`No firewall policies`,
                description: nodeId
                    ? t`Add firewall rules to every server on this node that customers can’t remove.`
                    : t`Add firewall rules to servers that customers can’t remove.`,
                action: addButton,
            }}
            dialogs={dialog}
        >
            <PageToolbar actions={addButton}>
                {data && data.unenforced.length > 0 && (
                    <FirewallOffNotice clusters={data.unenforced} />
                )}
            </PageToolbar>
            {isError && !policies ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <Card>
                    <FirewallPolicyTable
                        policies={policies}
                        onEdit={policy => setTarget({ mode: 'edit', policy })}
                        readOnly={
                            nodeId
                                ? policy => targetKind(policy) !== 'nodes'
                                : undefined
                        }
                    />
                </Card>
            )}
        </ListPage>
    )
}

export default FirewallPolicies
