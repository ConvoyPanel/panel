import StorageInventory from '@/features/nodes/components/Storages/StorageInventory.tsx'
import {
    STORAGE_REFRESH,
    storageInventoryQuery,
} from '@/features/nodes/storages/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { Card, CardContent } from '@/components/ui/Card'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'

const StorageInventoryPage = () => {
    const { t } = useLingui()
    const {
        data: storages,
        isError,
        refetch,
    } = useQuery({
        ...storageInventoryQuery,
        refetchInterval: STORAGE_REFRESH,
    })

    // Storage is added on a node, so the next step names where.
    return (
        <ListPage
            title={<Trans>Storage</Trans>}
            count={storages?.length}
            isLoading={!storages && !isError}
            empty={{
                illustration: 'storage',
                title: t`No storages`,
                description: t`Add a storage on one of your nodes.`,
            }}
        >
            {isError && !storages ? (
                <Card>
                    <CardContent>
                        <CollectionErrorState onRetry={refetch} />
                    </CardContent>
                </Card>
            ) : (
                <StorageInventory storages={storages} />
            )}
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/storage/')({
    component: StorageInventoryPage,
})
