import { adminAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import { SERVER_SUBJECT_TYPE } from '@/features/audit/subject-types.ts'
import ServerNotices from '@/features/servers/components/admin/detail/ServerNotices.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Heading } from '@/components/ui/Typography'

/** Everything done to this server, with who did it: no name is masked here. */
const ServerActivity = () => {
    const { t } = useLingui()
    const { serverId } = Route.useParams()
    const { page, setPage } = usePagination()

    const { data, isLoading, isError, refetch } = useQuery(
        adminAuditQueries.list({
            page,
            filters: {
                subject_id: Number(serverId),
                subject_type: SERVER_SUBJECT_TYPE,
            },
        })
    )

    // Nothing recorded on this server yet: the empty state is the page
    // (Empty board).
    if (data && data.pagination.total === 0) {
        return (
            <SimpleEmptyState
                page
                illustration={'log'}
                title={t`No activity`}
            />
        )
    }

    // The same column and rows as the audit log (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <Heading>
                <Trans>Activity</Trans>
            </Heading>
            <ServerNotices serverId={Number(serverId)} />
            <AuditFeed
                data={data}
                isLoading={isLoading}
                isError={isError}
                onRetry={refetch}
                page={page}
                onPageChange={setPage}
            />
        </div>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/servers/$serverId/activity'
)({
    component: ServerActivity,
})
