import { adminAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import { SERVER_SUBJECT_TYPE } from '@/features/audit/subject-types.ts'
import ServerNotices from '@/features/servers/components/admin/detail/ServerNotices.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import ListPage from '@/components/ui/ListPage'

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

    // The same column and rows as the audit log (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <ListPage
                title={<Trans>Activity</Trans>}
                count={data?.pagination.total}
                isLoading={!data && !isError}
                empty={{ illustration: 'log', title: t`No activity` }}
                notices={<ServerNotices serverId={Number(serverId)} />}
            >
                <AuditFeed
                    data={data}
                    isLoading={isLoading}
                    isError={isError}
                    onRetry={refetch}
                    page={page}
                    onPageChange={setPage}
                />
            </ListPage>
        </div>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/servers/$serverId/activity'
)({
    component: ServerActivity,
})
