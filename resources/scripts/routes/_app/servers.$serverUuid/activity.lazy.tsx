import { serverAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import ListPage from '@/components/ui/ListPage'

const ServerActivity = () => {
    const { serverUuid } = Route.useParams()
    const { page, setPage } = usePagination()

    const { data, isLoading, isError, refetch } = useQuery(
        serverAuditQueries.list(serverUuid, { page })
    )

    // The same column and rows as the admin audit log (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <ListPage
                title={<Trans>Activity</Trans>}
                count={data?.pagination.total}
                isLoading={!data && !isError}
                empty={{ illustration: 'log', title: t`No activity` }}
                notices={<ServerNotices />}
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

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/activity')({
    component: ServerActivity,
    // @ts-ignore
    meta: () => [{ title: t`Activity` }],
})
