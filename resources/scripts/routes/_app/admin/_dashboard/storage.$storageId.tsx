import { storageConsumersQuery } from '@/features/nodes/storages/api.ts'
import { processAxiosError, requireNumericIds } from '@/utils/http.ts'
import { createFileRoute } from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'

/*
 * No `staticData.title`: Breadcrumbs renders one crumb per match that has one,
 * and the parent already contributes "Storage" -- declaring it again here is
 * what produced "Storage > Storage". The storage's own name is on the page
 * heading, where it can be the real one rather than a static string.
 */
export const Route = createFileRoute(
    '/_app/admin/_dashboard/storage/$storageId'
)({
    beforeLoad: ({ params }) => requireNumericIds(params.storageId),
    // The consumers endpoint is the one keyed by this storage, so its 404 is
    // what turns an unknown id into the not-found page.
    loader: ({ params: { storageId } }) =>
        queryClient
            .ensureQueryData(storageConsumersQuery(Number(storageId)))
            .catch(processAxiosError),
})
