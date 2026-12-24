import {
    backupQueries,
    deleteBackup,
    restoreBackup,
    setBackupLock,
} from '@/features/servers/backups/api.ts'
import { serverQueries, useServer } from '@/features/servers/detail/api.ts'
import type { Backup } from '@/features/servers/types.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorCode, getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { format } from 'date-fns'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { toast } from '@/components/ui/Toast'

const isFinished = (backup: Backup) =>
    backup.errorCode === null && backup.completedAt !== null

const isRestorable = (backup: Backup) => isFinished(backup) && !backup.isMissing

/**
 * Restore and Delete for a row of the Backups tab, each behind its own
 * permission. Returns undefined when the viewer holds neither, so the table
 * leaves the menu out.
 *
 * The API's refusals (the server isn't stopped, the backup is locked) are
 * stated in the confirmation, the way user deletion refuses, rather than by
 * hiding the item.
 */
const useBackupActions = () => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    // The route's key, short or full, so the cache keys match the ones the
    // tab and the layout read.
    const { serverUuid } = useParams({ strict: false }) as {
        serverUuid: string
    }
    const { data: server } = useServer()

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: backupQueries.all(serverUuid),
        })

    const restore = useMutation({
        mutationFn: (backup: Backup) => restoreBackup(serverUuid, backup.uuid),
        onSuccess: async (_, backup) => {
            const name = isolate(backup.name)
            toast.add({
                title: t`Restoring from ${name}`,
                type: 'success',
            })
            // The server is now restoring, which the layout shows in place of
            // its tabs.
            await queryClient.invalidateQueries({
                queryKey: serverQueries.all(serverUuid),
                exact: true,
            })
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't restore the backup`),
                type: 'error',
            }),
    })

    const remove = useMutation({
        mutationFn: (backup: Backup) => deleteBackup(serverUuid, backup.uuid),
        onSuccess: async () => {
            toast.add({ title: t`Backup deleted`, type: 'success' })
            await refresh()
        },
        onError: e =>
            toast.add({
                title: getApiErrorMessage(e, t`Couldn't delete the backup`),
                type: 'error',
            }),
    })

    const lock = useMutation({
        mutationFn: (backup: Backup) =>
            setBackupLock(serverUuid, backup.uuid, !backup.isLocked),
        onSuccess: async (_, backup) => {
            toast.add({
                title: backup.isLocked ? t`Backup unlocked` : t`Backup locked`,
                type: 'success',
            })
            await refresh()
        },
        onError: (e, backup) =>
            toast.add({
                title: getApiErrorMessage(
                    e,
                    backup.isLocked
                        ? t`Couldn't unlock the backup`
                        : t`Couldn't lock the backup`
                ),
                type: 'error',
            }),
    })

    if (!server) return undefined

    const canRestore = server.permissions.includes('backup.restore')
    const canDelete = server.permissions.includes('backup.delete')

    if (!canRestore && !canDelete) return undefined

    const confirmRestore = async (backup: Backup) => {
        // Read when asked rather than subscribed to: the state polls, and the
        // tab doesn't need to re-render with it.
        let stopped = false
        let isGone = false
        try {
            const state = await queryClient.fetchQuery(
                serverQueries.state(serverUuid)
            )
            stopped = state.powerState === 'stopped'
        } catch (e) {
            isGone = getApiErrorCode(e) === 'guest_missing'
        }
        const serverName = isolate(server.name)
        const backupName = isolate(backup.name)
        const createdAt = format(backup.createdAt, 'PPp')

        const confirmed = await confirm(
            isGone
                ? {
                      title: t`Restore ${serverName} from ${backupName}?`,
                      description: t`The server's VM is gone from its node. It's created again from this backup from ${createdAt}, with the current plan and network. The firewall rules are those in the backup. Disks that aren't in it can't be recovered.`,
                      confirmText: t`Restore`,
                  }
                : stopped
                  ? {
                        title: t`Restore ${serverName} from ${backupName}?`,
                        description: t`Restoring replaces everything on the server's disks with this backup from ${createdAt}. Anything saved since then is lost. Disks added after this backup are kept and not changed. The current plan, network and firewall rules stay as they are.`,
                        confirmText: t`Restore`,
                        confirmButton: { variant: 'destructive' },
                    }
                  : {
                        title: t`Shut down ${serverName} first`,
                        description: t`A backup can only be restored while the server is stopped.`,
                        confirmText: t`Restore`,
                        cancelText: t`Close`,
                        confirmButton: {
                            variant: 'destructive',
                            disabled: true,
                        },
                        placement: 'center',
                    }
        )

        if (confirmed) restore.mutate(backup)
    }

    const confirmDelete = async (backup: Backup) => {
        const locked = backup.isLocked && isFinished(backup)
        const name = isolate(backup.name)

        const confirmed = await confirm(
            locked
                ? {
                      title: t`${name} is locked`,
                      description: t`A locked backup can't be deleted. Unlock it first.`,
                      confirmText: t`Delete`,
                      cancelText: t`Close`,
                      confirmButton: { variant: 'destructive', disabled: true },
                      placement: 'center',
                  }
                : {
                      title: t`Delete ${name}?`,
                      description: backup.isMissing
                          ? t`Its file was already deleted outside Convoy. This takes it off the list.`
                          : t`Deleting this backup removes its file from the backup storage. This can't be undone.`,
                      confirmText: t`Delete`,
                      confirmButton: { variant: 'destructive' },
                  }
        )

        if (confirmed) remove.mutate(backup)
    }

    const renderActions = (backup: Backup) => (
        <>
            {canRestore && (
                <DropdownMenuItem
                    // A failed or missing backup has nothing to restore, and
                    // one still being written isn't whole yet.
                    disabled={!isRestorable(backup) || restore.isPending}
                    onClick={() => confirmRestore(backup)}
                >
                    <Trans>Restore</Trans>
                </DropdownMenuItem>
            )}
            {canDelete && backup.errorCode === null && (
                <DropdownMenuItem
                    disabled={lock.isPending}
                    onClick={() => lock.mutate(backup)}
                >
                    {backup.isLocked ? (
                        <Trans>Unlock</Trans>
                    ) : (
                        <Trans>Lock</Trans>
                    )}
                </DropdownMenuItem>
            )}
            {canDelete && (
                <DropdownMenuItem
                    variant={'destructive'}
                    // Proxmox is still writing the file.
                    disabled={
                        (backup.errorCode === null &&
                            backup.completedAt === null) ||
                        remove.isPending
                    }
                    onClick={() => confirmDelete(backup)}
                >
                    <Trans>Delete</Trans>
                </DropdownMenuItem>
            )}
        </>
    )

    return renderActions
}

export default useBackupActions
