import { Backup, BackupErrorCode } from '@/features/servers/types.ts'

import { Badge } from '@/components/ui/Badge'
import { StatusDot } from '@/components/ui/Status'

/** What went wrong, for the codes that say more than "failed". */
const ERROR_LABELS: Record<BackupErrorCode, string | null> = {
    [BackupErrorCode.StorageExceeded]: 'Storage quota exceeded',
    [BackupErrorCode.Timeout]: 'Timed out',
    [BackupErrorCode.LimitReached]: 'Backup limit reached',
    [BackupErrorCode.Other]: null,
}

/**
 * Where a backup stands, from its error code and completion time: a failure
 * is a pill with its reason, a backup still being written a blue dot, a
 * finished one a quiet Ready (Backups board).
 */
const BackupStatus = ({ backup }: { backup: Backup }) => {
    if (backup.errorCode !== null) {
        const reason = ERROR_LABELS[backup.errorCode] ?? backup.errorMessage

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

    if (backup.completedAt === null) {
        return (
            <StatusDot tone='info' className='text-muted-foreground'>
                In progress
            </StatusDot>
        )
    }

    return (
        <StatusDot tone='success' className='text-muted-foreground'>
            Ready
        </StatusDot>
    )
}

export default BackupStatus
