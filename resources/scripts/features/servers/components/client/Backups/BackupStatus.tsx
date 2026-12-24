import { Backup, BackupErrorCode } from '@/features/servers/types.ts'
import { type MessageDescriptor, i18n } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'

import { Badge } from '@/components/ui/Badge'
import { LinearProgressBar } from '@/components/ui/Progress'
import { StatusDot } from '@/components/ui/Status'

/** What went wrong, for the codes that say more than "failed". */
const ERROR_LABELS: Record<BackupErrorCode, MessageDescriptor | null> = {
    [BackupErrorCode.StorageExceeded]: msg`Storage quota exceeded`,
    [BackupErrorCode.Timeout]: msg`Timed out`,
    [BackupErrorCode.LimitReached]: msg`Backup limit reached`,
    [BackupErrorCode.ArchiveMissing]: msg`No file on the storage`,
    [BackupErrorCode.NamespaceShared]: msg`Refused by the backup server`,
    [BackupErrorCode.StorageUnreachable]: msg`Couldn’t reach the storage`,
    [BackupErrorCode.Other]: null,
}

/** What went wrong, in words, or null when nothing more than "failed" is known. */
export const failureReason = (backup: Backup) => {
    if (backup.errorCode === null) return null

    // The message is only there for administrators, who can do something about it.
    if (
        backup.errorCode === BackupErrorCode.NamespaceShared &&
        backup.errorMessage !== null
    ) {
        return i18n._(
            msg`Another node uses this VMID in the backup server’s namespace. Give each node its own namespace.`
        )
    }

    // Names the storage, and what the node was told.
    if (
        backup.errorCode === BackupErrorCode.StorageUnreachable &&
        backup.errorMessage !== null
    ) {
        return backup.errorMessage
    }

    const label = ERROR_LABELS[backup.errorCode]

    return label ? i18n._(label) : backup.errorMessage
}

/**
 * Where a backup stands, from its error code and completion time: a failure
 * is a pill with its reason, a backup still being written a blue dot and
 * its percent once vzdump reports one, a finished one a quiet Ready, or the
 * node it is on when the server moved away from it (Backups board).
 */
const BackupStatus = ({
    backup,
    bar = true,
}: {
    backup: Backup
    /** Draw the progress meter beside the label. A phone row draws its own under the text. */
    bar?: boolean
}) => {
    const { t } = useLingui()
    if (backup.errorCode !== null) {
        const reason = failureReason(backup)

        return (
            <span className='flex min-w-0 items-center gap-2'>
                <Badge variant='danger'>
                    <Trans>Failed</Trans>
                </Badge>
                {reason && (
                    <span
                        // A long reason would push the columns after it out of the table.
                        className='text-hint text-muted-foreground max-w-52 truncate 2xl:max-w-md'
                        title={[...new Set([reason, backup.errorMessage])]
                            .filter(Boolean)
                            .join('\n')}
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
                <Trans>In progress</Trans>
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
                    <Trans>In progress</Trans>
                </StatusDot>
                {backup.progress !== null && (
                    <>
                        <LinearProgressBar
                            value={backup.progress}
                            aria-label={t`Backup progress`}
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

    if (backup.isMissing) {
        return (
            <StatusDot
                tone='neutral'
                className='text-muted-foreground'
                title={t`Its file was deleted outside Convoy.`}
            >
                <Trans>Missing</Trans>
            </StatusDot>
        )
    }

    if (backup.isLeftBehind) {
        const node = backup.leftOnNode

        return (
            <StatusDot
                tone='neutral'
                className='text-muted-foreground min-w-0'
                title={
                    node === null
                        ? t`It stayed on another node when the server moved, so it can't be restored. It can be deleted.`
                        : t`It stayed on ${node} when the server moved, so it can't be restored. It can be deleted.`
                }
            >
                <span className='truncate'>
                    {node === null ? (
                        <Trans>On another node</Trans>
                    ) : (
                        <Trans>
                            On <bdi>{node}</bdi>
                        </Trans>
                    )}
                </span>
            </StatusDot>
        )
    }

    if (backup.isUnrecognized) {
        return (
            <StatusDot
                tone='warning'
                className='text-muted-foreground min-w-0'
                title={t`It isn't of the VM this server has now. An administrator can check it and restore it.`}
            >
                <span className='truncate'>
                    <Trans>Not recognized</Trans>
                </span>
            </StatusDot>
        )
    }

    return (
        <StatusDot tone='success' className='text-muted-foreground'>
            <Trans>Ready</Trans>
        </StatusDot>
    )
}

export default BackupStatus
