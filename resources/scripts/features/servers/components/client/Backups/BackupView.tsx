import ScheduleTray from '@/features/backup-schedules/components/ScheduleTray.tsx'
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
import { useServer } from '@/features/servers/detail/api.ts'
import type { PaginatedBackups } from '@/features/servers/types.ts'
import usePagination from '@/hooks/use-pagination.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import useUrlSort from '@/hooks/use-url-sort.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'

import { Alert, AlertDescription } from '@/components/ui/Alert'
import { Card, CardContent } from '@/components/ui/Card'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { Heading } from '@/components/ui/Typography'

/**
 * The Backups tab: the title, the quota meters beside Create backup, the
 * schedules, and the backups (Backups board). A server that can't take a
 * backup at all gets the empty state as the whole page instead (Empty board).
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
    const renderActions = useBackupActions()

    const { data: server } = useServer(serverUuid)
    const canCreate = server?.permissions.includes('backup.create') ?? false
    const create = canCreate && (
        <CreateBackupModal
            serverUuid={serverUuid}
            mutate={mutate}
            blockedReason={quotaBlockedReason(quota)}
        />
    )

    // An empty list means different things, and why a server can't take a
    // backup is what the empty page has to say. A disabled button would
    // imply a door that isn't there, so neither page has one.
    if (data && data.pagination.total === 0) {
        if (quota?.isUnavailable) {
            return (
                <SimpleEmptyState
                    page
                    illustration={'backup'}
                    title={t`Backups aren’t enabled`}
                    description={t`Your administrator can add backup slots to this server.`}
                />
            )
        }

        if (quota?.hasNoStorage) {
            return (
                <SimpleEmptyState
                    page
                    illustration={'backup'}
                    title={t`Backups are unavailable`}
                    description={t`This server’s node has no backup storage. Your administrator can add one.`}
                />
            )
        }
    }

    return (
        <>
            <Heading>
                <Trans>Backups</Trans>
            </Heading>
            <PageToolbar actions={quota && !quota.isUnavailable && create}>
                <BackupQuota />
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
            {quota && !quota.isUnavailable && (
                <ScheduleTray serverUuid={serverUuid} />
            )}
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
        </>
    )
}

export default BackupView
