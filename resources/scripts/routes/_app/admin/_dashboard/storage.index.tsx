import { storageInventoryQuery } from '@/features/nodes/storages/api.ts'
import { createFileRoute } from '@tanstack/react-router'

import { prefetch } from '@/lib/prefetch.ts'

export const Route = createFileRoute('/_app/admin/_dashboard/storage/')({
    loader: () => prefetch(storageInventoryQuery),
})
