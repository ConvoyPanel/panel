import StorageDetail from '@/features/nodes/components/Storages/StorageDetail.tsx'
import { createLazyFileRoute } from '@tanstack/react-router'

const StorageDetailPage = () => {
    const { storageId } = Route.useParams()

    return <StorageDetail storageId={Number(storageId)} />
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/storage/$storageId'
)({
    component: StorageDetailPage,
})
