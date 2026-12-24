import { serverAuditQueries } from '@/features/audit/api.ts'
import AuditFeed from '@/features/audit/components/AuditFeed.tsx'
import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import usePagination from '@/hooks/use-pagination.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { createLazyFileRoute } from '@tanstack/react-router'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Heading from '@/components/ui/Typography/Heading.tsx'

const ServerActivity = () => {
    const { serverUuid } = Route.useParams()
    const { page, setPage } = usePagination()

    const { data, isLoading, isError, refetch } = useQuery(
        serverAuditQueries.list(serverUuid, { page })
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

    // The same column and rows as the admin audit log (Audit board).
    return (
        <div className={'mx-auto flex w-full max-w-[880px] flex-col gap-5'}>
            <Heading>
                <Trans>Activity</Trans>
            </Heading>
            <ServerNotices />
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

export const Route = createLazyFileRoute('/_app/servers/$serverUuid/activity')({
    component: ServerActivity,
    // @ts-ignore
    meta: () => [{ title: t`Activity` }],
})
