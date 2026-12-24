import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    backupQueries,
    deleteBackup,
    restoreBackup,
    setBackupLock,
} from '@/features/servers/backups/api.ts'
import ArchivedGuest from '@/features/servers/components/client/Backups/ArchivedGuest.tsx'
import { serverQueries, useServer } from '@/features/servers/detail/api.ts'
import type { Backup } from '@/features/servers/types.ts'
import { isolate } from '@/utils/bidi.ts'
import {
    getApiErrorCode,
    getApiErrorDetails,
    getApiErrorMessage,
} from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useMutation } from '@tanstack/react-query'
import { useParams } from '@tanstack/react-router'
import { format, isThisYear } from 'date-fns'

import { formatDayTime } from '@/lib/dates.ts'
import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { toast } from '@/components/ui/Toast'

type ArchivedGuestData = App.Data.Server.Backup.ArchivedGuestData

const isFinished = (backup: Backup) =>
    backup.errorCode === null && backup.completedAt !== null

const isRestorable = (backup: Backup) =>
    isFinished(backup) && !backup.isMissing && backup.leftOnNode === null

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
    const canConfirmGuest = useAdminPermission('servers.manage')

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: backupQueries.all(serverUuid),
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
    const canShutDown = server.permissions.includes('power.stop')
    const canDelete = server.permissions.includes('backup.delete')

    if (!canRestore && !canDelete) return undefined

    const confirmRestore = async (backup: Backup) => {
        // Read when asked rather than subscribed to: the state polls, and the
        // tab doesn't need to re-render with it.
        // A failed install has nothing running, and its state can't be read.
        let stopped = server.lifecycle === 'install_failed'
        let isGone = false
        try {
            const state = await queryClient.fetchQuery(
                serverQueries.state(serverUuid)
            )
            stopped ||= state.powerState === 'stopped'
        } catch (e) {
            isGone = getApiErrorCode(e) === 'guest_missing'
        }
        const serverName = isolate(server.name)
        const backupName = isolate(backup.name)
        const createdAt = isThisYear(backup.createdAt)
            ? formatDayTime(backup.createdAt)
            : format(backup.createdAt, 'PPp')

        // The VM in it, if the API doesn't know it as the server's. An
        // administrator can tell.
        const unknown: { guest?: ArchivedGuestData } = {}

        const shutDown = !isGone && !stopped

        const restore = {
            action: async () => {
                try {
                    await restoreBackup(serverUuid, backup.uuid, { shutDown })
                } catch (e) {
                    if (getApiErrorCode(e) === 'backup_not_recognized') {
                        unknown.guest = getApiErrorDetails<ArchivedGuestData>(e)
                    }

                    if (!unknown.guest) throw e
                }
            },
            actionError: t`Couldn't restore the backup`,
        }

        const confirmed = await confirm(
            isGone
                ? {
                      title: t`Restore ${serverName} from ${backupName}?`,
                      description: t`The VM is gone from its node and is created again from this backup from ${createdAt}. Disks that aren't in the backup can't be recovered.`,
                      confirmText: t`Restore`,
                      confirmButton: { variant: 'destructive' },
                      ...restore,
                  }
                : stopped || canShutDown
                  ? {
                        title: t`Restore ${serverName} from ${backupName}?`,
                        description: (
                            <>
                                {t`Everything saved since ${createdAt} is lost, and the password and SSH keys go back to what they were then.`}
                                {backup.hasNewerDisks && (
                                    <> {t`Disks added since then are kept.`}</>
                                )}
                                {shutDown && (
                                    <span className={'mt-2 block'}>
                                        {t`${serverName} shuts down and starts again afterwards.`}
                                    </span>
                                )}
                            </>
                        ),
                        confirmText: shutDown
                            ? t`Shut down and restore`
                            : t`Restore`,
                        confirmButton: { variant: 'destructive' },
                        ...restore,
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

        if (!confirmed) return

        if (
            unknown.guest &&
            !(await confirm({
                title: t`Was this ${serverName}'s VM?`,
                // A list, which a paragraph can't hold.
                description: (
                    <div>
                        <ArchivedGuest guest={unknown.guest} />
                    </div>
                ),
                alertDialogDescription: { asChild: true },
                confirmText: t`Restore`,
                confirmButton: { variant: 'destructive' },
                placement: 'center',
                action: () =>
                    restoreBackup(serverUuid, backup.uuid, {
                        confirmGuest: true,
                        shutDown,
                    }),
                actionError: restore.actionError,
            }))
        ) {
            return
        }

        // The server is now restoring, which the layout shows in place of its
        // tabs.
        await queryClient.invalidateQueries({
            queryKey: serverQueries.all(serverUuid),
            exact: true,
        })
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
                          : backup.addedSize === null
                            ? t`Deleting this backup removes its file from the backup storage. This can't be undone.`
                            : t`This can't be undone. Data that newer backups still use stays, so it can free less than its size.`,
                      confirmText: t`Delete`,
                      confirmButton: { variant: 'destructive' },
                      action: () => deleteBackup(serverUuid, backup.uuid),
                      actionError: t`Couldn't delete the backup`,
                  }
        )

        if (!confirmed) return

        toast.add({ title: t`Backup deleted`, type: 'success' })
        await refresh()
    }

    const renderActions = (backup: Backup) => (
        <>
            {canRestore && (
                <DropdownMenuItem
                    // A failed or missing backup has nothing to restore, one
                    // still being written isn't whole yet, and one that stayed
                    // on another node can't be read from here.
                    disabled={
                        !isRestorable(backup) ||
                        (backup.isUnrecognized && !canConfirmGuest)
                    }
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
                        backup.errorCode === null && backup.completedAt === null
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
