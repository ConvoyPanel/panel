import CreateStorageModal from '@/features/nodes/components/Storages/CreateStorageModal.tsx'
import DeleteStorageModal from '@/features/nodes/components/Storages/DeleteStorageModal.tsx'
import EditStorageModal from '@/features/nodes/components/Storages/EditStorageModal.tsx'
import LoadBalancerSidebar from '@/features/nodes/components/Storages/LoadBalancerSidebar.tsx'
import StorageList from '@/features/nodes/components/Storages/StorageList.tsx'
import { STORAGE_REFRESH, useStorages } from '@/features/nodes/storages/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

const NodeStorages = () => {
    const { t } = useLingui()
    const {
        data: storages,
        isLoading,
        isError,
        refetch,
    } = useStorages(undefined, { refetchInterval: STORAGE_REFRESH })

    const dialogs = (
        <>
            <DeleteStorageModal />
            <EditStorageModal />
        </>
    )

    // No storages on the node: the empty state is the page (Empty board).
    if (storages?.length === 0) {
        return (
            <>
                <SimpleEmptyState
                    page
                    illustration={'storage'}
                    title={t`No storages`}
                    description={t`Add a storage on this node.`}
                    action={<CreateStorageModal />}
                />
                {dialogs}
            </>
        )
    }

    return (
        <>
            <Heading>
                <Trans>Storages</Trans>
            </Heading>
            <PageToolbar
                actions={
                    <>
                        <LoadBalancerSidebar />
                        <CreateStorageModal />
                    </>
                }
            />
            {dialogs}
            {isError && !storages ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <Skeleton className={'rounded-tray h-40'} />
            ) : (
                <StorageList storages={storages ?? []} />
            )}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/storages')({
    component: NodeStorages,
})
