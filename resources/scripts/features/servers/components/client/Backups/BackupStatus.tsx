import { Backup, BackupErrorCode } from '@/features/servers/types.ts'

import { Badge } from '@/components/ui/Badge'
import { LinearProgressBar } from '@/components/ui/Progress'
import { StatusDot } from '@/components/ui/Status'

/** What went wrong, for the codes that say more than "failed". */
const ERROR_LABELS: Record<BackupErrorCode, string | null> = {
    [BackupErrorCode.StorageExceeded]: 'Storage quota exceeded',
    [BackupErrorCode.Timeout]: 'Timed out',
    [BackupErrorCode.LimitReached]: 'Backup limit reached',
    [BackupErrorCode.Other]: null,
}

/** What went wrong, in words, or null when nothing more than "failed" is known. */
export const failureReason = (backup: Backup) =>
    backup.errorCode === null
        ? null
        : (ERROR_LABELS[backup.errorCode] ?? backup.errorMessage)

/**
 * Where a backup stands, from its error code and completion time: a failure
 * is a pill with its reason, a backup still being written a blue dot and
 * its percent once vzdump reports one, a finished one a quiet Ready
 * (Backups board).
 */
const BackupStatus = ({
    backup,
    bar = true,
}: {
    backup: Backup
    /** Draw the progress meter beside the label. A phone row draws its own under the text. */
    bar?: boolean
}) => {
    if (backup.errorCode !== null) {
        const reason = failureReason(backup)

        return (
            <span className='flex min-w-0 items-center gap-2'>
                <Badge variant='danger'>Failed</Badge>
                {reason && (
                    <span
                        className='text-hint text-muted-foreground truncate'
                        title={backup.errorMessage ?? undefined}
                    >
                        {reason}
                    </span>
                )}
            </span>
        )
    }

    if (backup.completedAt === null && !bar) {
        return (
            <StatusDot tone='info' className='text-muted-foreground'>
                In progress
                {backup.progress !== null && (
                    <span className='tabular-nums'>{backup.progress}%</span>
                )}
            </StatusDot>
        )
    }

    if (backup.completedAt === null) {
        return (
            <span className='flex min-w-0 items-center gap-3'>
                <StatusDot tone='info' className='text-muted-foreground'>
                    In progress
                </StatusDot>
                {backup.progress !== null && (
                    <>
                        <LinearProgressBar
                            value={backup.progress}
                            aria-label='Backup progress'
                            className='w-24 min-w-8 shrink'
                        />
                        <span className='text-muted-foreground tabular-nums'>
                            {backup.progress}%
                        </span>
                    </>
                )}
            </span>
        )
    }

    return (
        <StatusDot tone='success' className='text-muted-foreground'>
            Ready
        </StatusDot>
    )
}

export default BackupStatus
