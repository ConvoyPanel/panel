import StorageInventory from '@/features/nodes/components/Storages/StorageInventory.tsx'
import { storageInventoryQuery } from '@/features/nodes/storages/api.ts'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

const StorageInventoryPage = () => {
    const {
        data: storages,
        isLoading,
        isError,
        refetch,
    } = useQuery(storageInventoryQuery)

    // No storage on any node: the empty state is the page (Empty board).
    // Storage is added on a node, so the next step names where.
    if (storages?.length === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'storage'}
                title={'No storages'}
                description={'Add a storage on one of your nodes.'}
            />
        )
    }

    return (
        <>
            <Heading>Storage</Heading>

            {isError && !storages ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : isLoading ? (
                <Skeleton className={'rounded-tray h-40'} />
            ) : (
                <StorageInventory storages={storages ?? []} />
            )}
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/storage/')({
    component: StorageInventoryPage,
})
