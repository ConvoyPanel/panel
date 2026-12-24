import Can from '@/features/auth/components/Can.tsx'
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
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import PageToolbar from '@/components/ui/PageToolbar'
import {
    SegmentedControl,
    SegmentedControlItem,
} from '@/components/ui/ToggleGroup'

type Scope = 'every' | PolicyTargetKind

const BackupPolicies = () => {
    const { t } = useLingui()
    const { data: policies, isError, refetch } = useBackupPolicies()
    const [target, setTarget] = useState<PolicyDialogTarget | null>(null)
    const [scope, setScope] = useState<Scope>('every')

    const addButton = (
        <Can permission='servers.manage'>
            <Button onClick={() => setTarget({ mode: 'new' })}>
                <IconPlus className='size-4' />
                <Trans>New policy</Trans>
            </Button>
        </Can>
    )

    const dialog = (
        <PolicyDialog target={target} close={() => setTarget(null)} />
    )

    const inScope = (kind: PolicyTargetKind) =>
        policies?.filter(policy => targetKind(policy) === kind)
    const shown = scope === 'every' ? policies : inScope(scope)

    return (
        <ListPage
            count={policies?.length}
            isLoading={!policies && !isError}
            empty={{
                permission: 'servers.manage',
                illustration: 'backup',
                title: t`No backup policies`,
                description: t`Back up every server on the panel, or only tagged ones.`,
                action: addButton,
            }}
            dialogs={dialog}
        >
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
            ) : (
                <Card>
                    <PolicyTable
                        policies={shown}
                        filter={scope === 'every' ? undefined : scope}
                        onEdit={policy => setTarget({ mode: 'edit', policy })}
                    />
                </Card>
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/policies/backups'
)({
    component: BackupPolicies,
})
