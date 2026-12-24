import { scheduleQueries } from '@/features/backup-schedules/api.ts'
import ScheduleTray, {
    ScheduleTraySkeleton,
} from '@/features/backup-schedules/components/ScheduleTray.tsx'
import {
    backupQueries,
    quotaBlockedReason,
    useBackupListParams,
    useBackupQuota,
} from '@/features/servers/backups/api.ts'
import BackupQuota from '@/features/servers/components/client/Backups/BackupQuota.tsx'
import BackupTable from '@/features/servers/components/client/Backups/BackupTable.tsx'
import CreateBackupModal from '@/features/servers/components/client/Backups/CreateBackupModal.tsx'
import RestoreFailureNotice from '@/features/servers/components/client/Backups/RestoreFailureNotice.tsx'
import useBackupActions from '@/features/servers/components/client/Backups/use-backup-actions.tsx'
import ServerNotices from '@/features/servers/components/client/Status/ServerNotices.tsx'
import { useServer } from '@/features/servers/detail/api.ts'
import type { PaginatedBackups } from '@/features/servers/types.ts'
import usePagination from '@/hooks/use-pagination.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { useEffect, useRef } from 'react'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Card, CardContent } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import ListPage from '@/components/ui/ListPage'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Skeleton from '@/components/ui/Skeleton.tsx'

/**
 * The Backups tab: the title, the quota meters beside Create backup, the
 * schedules, and the backups (Backups board). A server that can't take a
 * backup at all gets only the title and the empty state.
 */
const BackupView = () => {
    const { t } = useLingui()
    const { page, setPage } = usePagination()
    const { sorting, setSorting } = useUrlSort()
    const params = useBackupListParams()
    const { serverUuid } = useParams({ strict: false }) as {
        serverUuid: string
    }
    const { data, isPlaceholderData, isError, refetch } = useQuery(
        backupQueries.list(serverUuid, params)
    )
    const mutate = useQueryMutator<PaginatedBackups>(
        backupQueries.list(serverUuid, params).queryKey
    )
    const quota = useBackupQuota()
    // The quota comes with the list. When that failed, the table says so and
    // nothing else is on its way.
    const isLoading = !quota && !isError
    // How many schedules there are decides where the backups start, so they
    // come after them.
    const { isPending: isLoadingSchedules } = useQuery(
        scheduleQueries.list(serverUuid)
    )
    const hasSchedules = !!quota && !quota.isUnavailable
    const renderActions = useBackupActions()

    // The schedules show how many slots are taken, which every backup that
    // comes or goes changes.
    const queryClient = useQueryClient()
    const backupCount = data?.backupCount
    const previousCount = useRef(backupCount)
    useEffect(() => {
        const previous = previousCount.current
        previousCount.current = backupCount
        if (previous === undefined || previous === backupCount) return

        void queryClient.invalidateQueries({
            queryKey: scheduleQueries.all(serverUuid),
        })
    }, [backupCount, queryClient, serverUuid])

    const { data: server } = useServer(serverUuid)
    const canCreate = server?.permissions.includes('backup.create') ?? false
    const create = canCreate && (
        <CreateBackupModal
            serverUuid={serverUuid}
            mutate={mutate}
            blockedReason={quotaBlockedReason(quota)}
            canCompress={data?.canCompress}
        />
    )

    // An empty list means different things, and why a server can't take a
    // backup is what the empty page has to say. A disabled button would
    // imply a door that isn't there, so neither page has one. One that can
    // has its schedules to show, so it is not an empty page.
    const hasNone = !!data && data.pagination.total === 0
    const reason =
        !hasNone || !quota
            ? null
            : quota.isUnavailable
              ? {
                    title: t`Backups aren’t enabled`,
                    description: t`Your administrator can add backup slots to this server.`,
                }
              : quota.hasNoStorage
                ? {
                      title: t`Backups are unavailable`,
                      description: t`This server’s node has no backup storage. Your administrator can add one.`,
                  }
                : null

    return (
        <ListPage
            title={<Trans>Backups</Trans>}
            count={data && (reason ? 0 : data.pagination.total || 1)}
            isLoading={!data && !isError}
            empty={{ illustration: 'backup', title: '', ...reason }}
            notices={<ServerNotices />}
        >
            <PageToolbar
                actions={
                    isLoading
                        ? canCreate && <Skeleton className={'h-[34px] w-32'} />
                        : quota && !quota.isUnavailable && create
                }
            >
                <BackupQuota isLoading={isLoading} />
            </PageToolbar>
            <RestoreFailureNotice />
            {quota?.isUnavailable && (
                <Alert>
                    <AlertDescription>
                        <Trans>
                            This server's backup limit is 0, so no new backups
                            can be made. Your administrator can raise it.
                        </Trans>
                    </AlertDescription>
                </Alert>
            )}
            {isLoading && <ScheduleTraySkeleton />}
            {hasSchedules && <ScheduleTray serverUuid={serverUuid} />}
            {!isLoading && !(hasSchedules && isLoadingSchedules) && (
                <BackupTable
                    data={data}
                    page={page}
                    onPageChange={setPage}
                    sorting={sorting}
                    onSortingChange={next => {
                        setSorting(next)
                        void setPage(1)
                    }}
                    isPlaceholderData={isPlaceholderData}
                    isError={isError}
                    onRetry={refetch}
                    renderActions={renderActions}
                    emptyState={
                        <Card>
                            <CardContent>
                                <SimpleEmptyState
                                    illustration={'backup'}
                                    title={t`No backups`}
                                    description={
                                        canCreate
                                            ? t`Create one now, or add a schedule to make them automatically.`
                                            : undefined
                                    }
                                />
                            </CardContent>
                        </Card>
                    }
                />
            )}
        </ListPage>
    )
}

export default BackupView
