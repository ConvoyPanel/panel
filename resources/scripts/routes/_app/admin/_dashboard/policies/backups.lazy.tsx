import { useBackupPolicies } from '@/features/backup-policies/api.ts'
import PolicyDialog, {
    type PolicyDialogTarget,
} from '@/features/backup-policies/components/PolicyDialog.tsx'
import PolicyTable from '@/features/backup-policies/components/PolicyTable.tsx'
import {
    type PolicyTargetKind,
    targetKind,
} from '@/features/policies/target.ts'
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
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

type Scope = 'every' | PolicyTargetKind

const BackupPolicies = () => {
    const { t } = useLingui()
    const { data: policies, isLoading, isError, refetch } = useBackupPolicies()
    const [target, setTarget] = useState<PolicyDialogTarget | null>(null)
    const [scope, setScope] = useState<Scope>('every')

    const addButton = (
        <Button onClick={() => setTarget({ mode: 'new' })}>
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
                    description={t`Back up every server on the panel, or only tagged ones.`}
                    action={addButton}
                />
                {dialog}
            </>
        )
    }

    const inScope = (kind: PolicyTargetKind) =>
        policies?.filter(policy => targetKind(policy) === kind)
    const shown = scope === 'every' ? policies : inScope(scope)

    return (
        <>
            <PageToolbar actions={addButton}>
                <SegmentedControl
                    value={scope}
                    onValueChange={value => setScope(value as Scope)}
                    aria-label={t`Applies to`}
                >
                    <SegmentedControlItem
                        value='every'
                        count={policies?.length}
                    >
                        <Trans>All</Trans>
                    </SegmentedControlItem>
                    <SegmentedControlItem
                        value='all'
                        count={inScope('all')?.length}
                    >
                        <Trans>All nodes</Trans>
                    </SegmentedControlItem>
                    <SegmentedControlItem
                        value='nodes'
                        count={inScope('nodes')?.length}
                    >
                        <Trans>Tagged nodes</Trans>
                    </SegmentedControlItem>
                    <SegmentedControlItem
                        value='servers'
                        count={inScope('servers')?.length}
                    >
                        <Trans>Tagged servers</Trans>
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
    '/_app/admin/_dashboard/policies/backups'
)({
    component: BackupPolicies,
})
