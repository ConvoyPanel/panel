import StorageInventory from '@/features/nodes/components/Storages/StorageInventory.tsx'
import {
    STORAGE_REFRESH,
    storageInventoryQuery,
} from '@/features/nodes/storages/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
    const { t } = useLingui()
    const {
        data: storages,
        isLoading,
        isError,
        refetch,
    } = useQuery({
        ...storageInventoryQuery,
        refetchInterval: STORAGE_REFRESH,
    })

    // No storage on any node: the empty state is the page (Empty board).
    // Storage is added on a node, so the next step names where.
    if (storages?.length === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'storage'}
                title={t`No storages`}
                description={t`Add a storage on one of your nodes.`}
            />
        )
    }

    return (
        <>
            <Heading>
                <Trans>Storage</Trans>
            </Heading>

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
