import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    backupQueries,
    deleteBackup,
    restoreBackup,
    setBackupLock,
} from '@/features/servers/backups/api.ts'
import {
    sendPowerCommand,
    serverQueries,
    useServer,
} from '@/features/servers/detail/api.ts'
import type { Backup } from '@/features/servers/types.ts'
import { isolate } from '@/utils/bidi.ts'
import {
    getApiErrorCode,
    getApiErrorMessage,
    getApiErrorReason,
} from '@/utils/http.ts'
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

const isRestorable = (backup: Backup) =>
    isFinished(backup) && !backup.isMissing && backup.leftOnNode === null

/** How long a shutdown gets before the restore is given up. */
const SHUTDOWN_LIMIT_MS = 5 * 60_000

/** Shuts the server down and waits until it is off. False when it stays up. */
const shutDown = async (serverUuid: string): Promise<boolean> => {
    await sendPowerCommand(serverUuid, 'shutdown')

    const deadline = Date.now() + SHUTDOWN_LIMIT_MS
    while (Date.now() < deadline) {
        const state = await queryClient
            .fetchQuery({ ...serverQueries.state(serverUuid), staleTime: 0 })
            .catch(() => undefined)

        if (state && !state.pendingPowerAction) {
            if (state.powerState === 'stopped') return true
            if (state.lastPowerAction?.ok === false) return false
        }

        await new Promise(resolve => setTimeout(resolve, 2_000))
    }

    return false
}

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
        const createdAt = format(backup.createdAt, 'PPp')

        // Why the API doesn't recognize the VM in it as the server's, which an
        // administrator can settle.
        const doubt: { reason?: string } = {}

        const restore = {
            action: async () => {
                try {
                    await restoreBackup(serverUuid, backup.uuid)
                } catch (e) {
                    if (
                        !canConfirmGuest ||
                        getApiErrorCode(e) !== 'backup_not_recognized'
                    ) {
                        throw e
                    }

                    doubt.reason = getApiErrorReason(e)
                }
            },
            actionError: t`Couldn't restore the backup`,
        }

        const confirmed = await confirm(
            isGone
                ? {
                      title: t`Restore ${serverName} from ${backupName}?`,
                      description: t`The server's VM is gone from its node. It's created again from this backup from ${createdAt}, with the current plan and network. The firewall rules are those in the backup. Disks that aren't in it can't be recovered.`,
                      confirmText: t`Restore`,
                      confirmButton: { variant: 'destructive' },
                      ...restore,
                  }
                : stopped || canShutDown
                  ? {
                        title: t`Restore ${serverName} from ${backupName}?`,
                        description: t`Everything on the server's disks is replaced with this backup from ${createdAt}. Anything saved since then is lost, and the server's password and SSH keys go back to what they were then. Disks added after this backup are kept and not changed. The current plan, network and firewall rules stay as they are.`,
                        confirmText: stopped
                            ? t`Restore`
                            : t`Shut down and restore`,
                        confirmButton: { variant: 'destructive' },
                        // Shutting down first can take minutes, so that
                        // happens after the dialog.
                        ...(stopped && restore),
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

        if (!isGone && !stopped) {
            const id = `restore:${serverUuid}`
            toast.add({
                id,
                title: t`Shutting down ${serverName} to restore it…`,
                type: 'loading',
            })
            const isOff = await shutDown(serverUuid).catch(() => false)
            toast.close(id)

            if (!isOff) {
                toast.add({
                    title: t`${serverName} didn't shut down`,
                    description: t`Nothing was restored. Shut it down or stop it, then restore again.`,
                    type: 'error',
                })

                return
            }

            try {
                await restore.action()
            } catch (e) {
                toast.add({
                    title: restore.actionError,
                    description: getApiErrorReason(e),
                    type: 'error',
                })

                return
            }
        }

        if (
            doubt.reason &&
            !(await confirm({
                title: t`Was this ${serverName}'s VM?`,
                description: doubt.reason,
                confirmText: t`Restore`,
                confirmButton: { variant: 'destructive' },
                placement: 'center',
                action: () =>
                    restoreBackup(serverUuid, backup.uuid, {
                        confirmGuest: true,
                    }),
                actionError: restore.actionError,
            }))
        ) {
            return
        }

        toast.add({ title: t`Restoring from ${backupName}`, type: 'success' })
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
