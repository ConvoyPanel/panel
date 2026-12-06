import {
    backupQueries,
    quotaBlockedReason,
    useBackupQuota,
} from '@/features/servers/backups/api.ts'
import BackupQuota from '@/features/servers/components/client/Backups/BackupQuota.tsx'
import BackupTable from '@/features/servers/components/client/Backups/BackupTable.tsx'
import CreateBackupModal from '@/features/servers/components/client/Backups/CreateBackupModal.tsx'
import type { PaginatedBackups } from '@/features/servers/types.ts'
import usePagination from '@/hooks/use-pagination.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { useQuery } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'

import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { Heading } from '@/components/ui/Typography'

/**
 * The Backups tab. With backups: the title, the quota meters beside Create
 * backup, and the table (Backups board). With none, the empty state is the
 * whole page and has no title over it (Empty board).
 */
const BackupView = () => {
    const { page, setPage } = usePagination()
    const { serverUuid } = useParams({ strict: false }) as {
        serverUuid: string
    }
    const { data, isPlaceholderData, isError, refetch } = useQuery(
        backupQueries.list(serverUuid, { page })
    )
    const mutate = useQueryMutator<PaginatedBackups>(
        backupQueries.list(serverUuid, { page }).queryKey
    )
    const quota = useBackupQuota()

    const create = (
        <CreateBackupModal
            serverUuid={serverUuid}
            mutate={mutate}
            blockedReason={quotaBlockedReason(quota)}
        />
    )

    if (data && data.pagination.total === 0) {
        // An empty list means three different things, and why a server can't
        // take a backup is what the empty page has to say. Only the last is
        // an invitation, so only the last gets the action; a disabled button
        // would imply a door that isn't there.
        if (quota?.isUnavailable) {
            return (
                <SimpleEmptyState
                    page
                    illustration={'backup'}
                    title='Backups aren’t enabled'
                    description='Your administrator can add backup slots to this server.'
                />
            )
        }

        if (quota?.hasNoStorage) {
            return (
                <SimpleEmptyState
                    page
                    illustration={'backup'}
                    title='Backups are unavailable'
                    description='This server’s node has no backup storage. Your administrator can add one.'
                />
            )
        }

        return (
            <SimpleEmptyState
                page
                illustration={'backup'}
                title='No backups'
                description='Create a backup of this server.'
                action={create}
            />
        )
    }

    return (
        <>
            <Heading>Backups</Heading>
            <PageToolbar actions={quota && !quota.isUnavailable && create}>
                <BackupQuota />
            </PageToolbar>
            <BackupTable
                data={data}
                page={page}
                onPageChange={setPage}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
            />
        </>
    )
}

export default BackupView
