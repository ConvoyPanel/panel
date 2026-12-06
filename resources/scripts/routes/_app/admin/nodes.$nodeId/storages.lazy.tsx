import CreateStorageModal from '@/features/nodes/components/Storages/CreateStorageModal.tsx'
import DeleteStorageModal from '@/features/nodes/components/Storages/DeleteStorageModal.tsx'
import EditStorageModal from '@/features/nodes/components/Storages/EditStorageModal.tsx'
import LoadBalancerSidebar from '@/features/nodes/components/Storages/LoadBalancerSidebar.tsx'
import StorageList from '@/features/nodes/components/Storages/StorageList.tsx'
import { useStorages } from '@/features/nodes/storages/api.ts'
import { IconDatabase } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/storages')({
    component: NodeStorages,
})

function NodeStorages() {
    const { data: storages, isLoading, isError, refetch } = useStorages()

    return (
        <>
            <Heading>Storages</Heading>
            {Boolean(storages?.length) && (
                <PageToolbar
                    actions={
                        <>
                            <LoadBalancerSidebar />
                            <CreateStorageModal />
                        </>
                    }
                />
            )}
            <DeleteStorageModal />
            <EditStorageModal />
            {isError && !storages ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <div className={'flex flex-col gap-2'}>
                    {Array.from({ length: 4 }).map((_, index) => (
                        <Skeleton key={index} className={'h-24'} />
                    ))}
                </div>
            ) : storages?.length === 0 ? (
                <Card>
                    <CardContent>
                        <SimpleEmptyState
                            icon={IconDatabase}
                            title={'No storages'}
                            description={
                                'Add a storage to enable server deployments and resource management.'
                            }
                            action={<CreateStorageModal />}
                        />
                    </CardContent>
                </Card>
            ) : (
                <StorageList storages={storages ?? []} />
            )}
        </>
    )
}
