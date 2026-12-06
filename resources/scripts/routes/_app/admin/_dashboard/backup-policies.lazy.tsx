import { useBackupPolicies } from '@/features/backup-policies/api.ts'
import PolicyDialog, {
    type PolicyDialogTarget,
} from '@/features/backup-policies/components/PolicyDialog.tsx'
import PolicyTable from '@/features/backup-policies/components/PolicyTable.tsx'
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
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'
import { Heading } from '@/components/ui/Typography'

type Scope = 'all' | 'panel' | 'nodes'

const BackupPolicies = () => {
    const { data: policies, isLoading, isError, refetch } = useBackupPolicies()
    const [target, setTarget] = useState<PolicyDialogTarget | null>(null)
    const [scope, setScope] = useState<Scope>('all')

    const addButton = (
        <Button onClick={() => setTarget({ mode: 'new' })}>
            <IconPlus className='size-4' /> New policy
        </Button>
    )

    const dialog = (
        <PolicyDialog target={target} close={() => setTarget(null)} />
    )

    // None at all: the empty state is the page (Empty board).
    if (policies && policies.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration='backup'
                    title='No backup policies'
                    description='Back up every server on the panel, or on the nodes you pick.'
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    const panelWide = policies?.filter(policy => policy.appliesToAllNodes) ?? []
    const onNodes = policies?.filter(policy => !policy.appliesToAllNodes) ?? []
    const shown =
        scope === 'panel' ? panelWide : scope === 'nodes' ? onNodes : policies

    return (
        <>
            <Heading>Backup policies</Heading>
            <PageToolbar actions={addButton}>
                <SegmentedControl
                    value={scope}
                    onValueChange={value => setScope(value as Scope)}
                    aria-label='Applies to'
                >
                    <SegmentedControlItem value='all' count={policies?.length}>
                        All
                    </SegmentedControlItem>
                    <SegmentedControlItem
                        value='panel'
                        count={panelWide.length}
                    >
                        All nodes
                    </SegmentedControlItem>
                    <SegmentedControlItem value='nodes' count={onNodes.length}>
                        Selected nodes
                    </SegmentedControlItem>
                </SegmentedControl>
            </PageToolbar>
            {isError && !policies ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading || !shown ? (
                <Skeleton className='rounded-tray h-48' />
            ) : (
                <Card>
                    <PolicyTable
                        policies={shown}
                        onEdit={policy => setTarget({ mode: 'edit', policy })}
                    />
                </Card>
            )}
            {dialog}
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/backup-policies'
)({
    component: BackupPolicies,
})
