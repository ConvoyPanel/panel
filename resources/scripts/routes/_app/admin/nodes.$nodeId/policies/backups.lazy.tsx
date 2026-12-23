import { useBackupPolicies } from '@/features/backup-policies/api.ts'
import PolicyDialog, {
    type PolicyDialogTarget,
} from '@/features/backup-policies/components/PolicyDialog.tsx'
import PolicyTable from '@/features/backup-policies/components/PolicyTable.tsx'
import { useNode } from '@/features/nodes/api.ts'
import { targetKind } from '@/features/policies/target.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import PageToolbar from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'

/**
 * The policies that back up this node's servers: the panel-wide ones and those
 * for tagged servers, shown and linked to Backup policies, and the ones whose
 * tags the node carries, edited here (Node policies board).
 */
const NodeBackupPolicies = () => {
    const { t } = useLingui()
    const { nodeId } = Route.useParams()
    const id = Number(nodeId)
    const { data: node } = useNode(id)
    const {
        data: policies,
        isLoading,
        isError,
        refetch,
    } = useBackupPolicies(id)
    const [target, setTarget] = useState<PolicyDialogTarget | null>(null)

    const addButton = (
        <Button
            onClick={() =>
                setTarget({ mode: 'new', nodeTags: node?.tags ?? [] })
            }
        >
            <IconPlus className='size-4' />
            <Trans>New policy</Trans>
        </Button>
    )

    const dialog = (
        <PolicyDialog target={target} close={() => setTarget(null)} />
    )

    if (policies && policies.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    illustration='backup'
                    title={t`No backup policies`}
                    description={t`Back up every server on this node on a schedule.`}
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    // Panel-wide first, as servers see them.
    const sorted = policies && [
        ...policies.filter(policy => policy.appliesToAllNodes),
        ...policies.filter(policy => !policy.appliesToAllNodes),
    ]

    return (
        <>
            <PageToolbar actions={addButton} />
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
                    <PolicyTable
                        policies={sorted}
                        onEdit={policy => setTarget({ mode: 'edit', policy })}
                        readOnly={policy => targetKind(policy) !== 'nodes'}
                    />
                </Card>
            )}
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/nodes/$nodeId/policies/backups'
)({
    component: NodeBackupPolicies,
})
