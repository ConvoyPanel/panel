import StorageInventory from '@/features/nodes/components/Storages/StorageInventory.tsx'
import { storageInventoryQuery } from '@/features/nodes/storages/api.ts'
import { IconDatabase } from '@tabler/icons-react'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { Heading } from '@/components/ui/Typography'

export const Route = createLazyFileRoute('/_app/admin/_dashboard/storage/')({
    component: StorageInventoryPage,
})

function StorageInventoryPage() {
    const {
        data: storages,
        isLoading,
        isError,
        refetch,
    } = useQuery(storageInventoryQuery)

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
                <div className={'flex flex-col gap-2'}>
                    {Array.from({ length: 4 }).map((_, index) => (
                        <Skeleton key={index} className={'h-16'} />
                    ))}
                </div>
            ) : storages?.length === 0 ? (
                <Card>
                    <CardContent>
                        <SimpleEmptyState
                            icon={IconDatabase}
                            title={'No storage yet'}
                            description={
                                'Register storage on a node to deploy servers there.'
                            }
                        />
                    </CardContent>
                </Card>
            ) : (
                <StorageInventory storages={storages ?? []} />
            )}
        </>
    )
}
