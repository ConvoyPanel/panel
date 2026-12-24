import { useNode } from '@/features/nodes/api.ts'
import CreateStorageModal from '@/features/nodes/components/Storages/CreateStorageModal.tsx'
import DeleteStorageModal from '@/features/nodes/components/Storages/DeleteStorageModal.tsx'
import EditStorageModal from '@/features/nodes/components/Storages/EditStorageModal.tsx'
import LoadBalancerSidebar from '@/features/nodes/components/Storages/LoadBalancerSidebar.tsx'
import { storageTitle } from '@/features/nodes/components/Storages/StorageCells.tsx'
import StorageList from '@/features/nodes/components/Storages/StorageList.tsx'
import { STORAGE_REFRESH, useStorages } from '@/features/nodes/storages/api.ts'
import type { NodeStorage } from '@/features/nodes/types.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { formatDayTime } from '@/lib/dates.ts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'
import { Card, CardContent } from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import { PageToolbar } from '@/components/ui/PageToolbar'

/**
 * The figures are the ones the status poll recorded. When it can't get new
 * ones, the page says why and how old these are.
 */
const StaleFiguresNotice = ({ storages }: { storages: NodeStorage[] }) => {
    const { data: node } = useNode()
    const stale = storages.filter(
        storage => !storage.online && storage.observedAt !== null
    )

    if (!node || stale.length === 0) return null

    // The newest of them, which is when the reports stopped.
    const at = formatDayTime(
        new Date(
            Math.max(...stale.map(storage => Date.parse(storage.observedAt!)))
        )
    )

    if (node.status !== 'online') {
        return (
            <Alert variant={'warning'}>
                <AlertTitle>
                    <Trans>The node isn’t answering</Trans>
                </AlertTitle>
                <AlertDescription>
                    <Trans>These figures are from {at}.</Trans>
                </AlertDescription>
            </Alert>
        )
    }

    const names = stale.map(storageTitle).join(', ')

    return (
        <Alert variant={'warning'}>
            <AlertTitle>
                <Trans>No new figures for {names}</Trans>
            </AlertTitle>
            <AlertDescription>
                <Trans>
                    Proxmox last read these at {at}. A storage that doesn’t
                    respond, such as a network share that’s gone, stops it from
                    reading the node’s other storages too.
                </Trans>
            </AlertDescription>
        </Alert>
    )
}

const NodeStorages = () => {
    const { t } = useLingui()
    const {
        data: storages,
        isError,
        refetch,
    } = useStorages(undefined, { refetchInterval: STORAGE_REFRESH })

    const dialogs = (
        <>
            <DeleteStorageModal />
            <EditStorageModal />
        </>
    )

    return (
        <ListPage
            title={<Trans>Storages</Trans>}
            count={storages?.length}
            isLoading={!storages && !isError}
            empty={{
                illustration: 'storage',
                title: t`No storages`,
                description: t`Add a storage on this node.`,
                action: <CreateStorageModal />,
            }}
            dialogs={dialogs}
        >
            <PageToolbar
                actions={
                    <>
                        <LoadBalancerSidebar />
                        <CreateStorageModal />
                    </>
                }
            />
            <StaleFiguresNotice storages={storages ?? []} />
            {isError && !storages ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <StorageList storages={storages} />
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/storages')({
    component: NodeStorages,
})
