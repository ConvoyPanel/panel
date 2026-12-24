import { useSetServerSuspension } from '@/features/servers/admin/api.ts'
import { useLeaveMigrationQueue } from '@/features/servers/admin/migration.ts'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    PowerMenuItems,
    phonePowerActions,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import {
    type ServerStateData,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import {
    IconDots,
    IconLock,
    IconLockOpen,
    IconTrash,
} from '@tabler/icons-react'
import { useNavigate } from '@tanstack/react-router'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { NoticeLine } from '@/components/ui/Notice'
import { PageToolbar } from '@/components/ui/PageToolbar'
import { toast } from '@/components/ui/Toast'

const sentTitles: Record<PowerAction, (name: string) => string> = {
    start: name => t`Starting ${name}`,
    restart: name => t`Restarting ${name}`,
    shutdown: name => t`Shutting down ${name}`,
    kill: name => t`Stopping ${name}`,
}

interface Props {
    server: Server
    state: ServerStateData | undefined
    /** The state could not be read, which disables the power buttons. */
    unknown: boolean
}

/**
 * The admin overview's actions, under the heading: Migrate, Restart and Shut
 * down (Start once stopped), and a ⋯ menu with Force off, Suspend
 * (Unsuspend once suspended) and Delete. On a phone Restart and Shut down are
 * in the ⋯ menu too, so the row fits.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const power = useSendPowerCommand(server.uuid)
    const suspension = useSetServerSuspension()
    const name = isolate(server.name)
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        // The server is gone or going; the list shows which.
        onDeleted: () => navigate({ to: '/admin/servers' }),
    })

    const onAction = async (action: PowerAction) => {
        if (action === 'start') {
            try {
                await power.mutateAsync(action)
            } catch (e) {
                toast.add({
                    title: t`Power action failed`,
                    description: getApiErrorReason(e),
                    type: 'error',
                })

                return
            }
        } else if (
            !(await confirm({
                ...powerConfirmation(action, server.name),
                action: () => power.mutateAsync(action),
                actionError: t`Power action failed`,
            }))
        ) {
            return
        }

        toast.add({ title: sentTitles[action](name), type: 'success' })
    }

    const suspended = !!server.suspendedAt

    // The API force-stops the guest on suspend, and on unsuspend starts one
    // that was running, so the confirmation says so.
    const toggleSuspension = async () => {
        const ok = await confirm({
            ...(suspended
                ? {
                      title: t`Unsuspend ${name}?`,
                      description: t`Its owner can use it again. It starts if it was running when it was suspended.`,
                      confirmText: t`Unsuspend`,
                  }
                : {
                      title: t`Suspend ${name}?`,
                      description: t`The server is stopped without shutting down, and its owner can’t use it until it’s unsuspended. Anything on it that isn’t saved is lost.`,
                      confirmText: t`Suspend`,
                      confirmButton: { variant: 'destructive' as const },
                  }),
            action: () =>
                suspension.mutateAsync({
                    uuid: server.uuid,
                    suspended: !suspended,
                }),
            actionError: suspended
                ? t`Couldn’t unsuspend the server`
                : t`Couldn’t suspend the server`,
        })

        if (ok) {
            toast.add({
                title: suspended
                    ? t`Unsuspended ${name}`
                    : t`Suspended ${name}`,
                type: 'success',
            })
        }
    }

    // The API refuses a suspension while the server is being deleted or its
    // deletion failed. A failed deletion can be run again; a running one can't.
    const deleting =
        server.lifecycle === ServerLifecycle.Deleting ||
        server.lifecycle === ServerLifecycle.DeletionFailed

    const powerState = unknown ? undefined : state?.powerState
    const busy =
        state?.pendingPowerAction?.command ??
        (power.isPending ? power.variables : undefined)
    const phonePower = phonePowerActions(powerState, () => true).length > 0

    return (
        <>
            <PageToolbar
                actions={
                    <>
                        <MigrateServerModal server={server} />
                        <PowerButtons
                            powerState={powerState}
                            busy={busy}
                            allowed={() => true}
                            onAction={onAction}
                        />
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button
                                    variant={'ghost'}
                                    size={'icon'}
                                    aria-label={t`More actions`}
                                >
                                    <IconDots />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align={'end'}
                                className={'w-48'}
                            >
                                <PowerMenuItems
                                    powerState={powerState}
                                    busy={busy}
                                    allowed={() => true}
                                    onAction={onAction}
                                />
                                {phonePower && (
                                    <DropdownMenuSeparator
                                        className={'sm:hidden'}
                                    />
                                )}
                                <KillMenuItem
                                    powerState={powerState}
                                    busy={busy}
                                    onAction={onAction}
                                />
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    variant={
                                        suspended ? 'default' : 'destructive'
                                    }
                                    disabled={suspension.isPending || deleting}
                                    onClick={toggleSuspension}
                                >
                                    {suspended ? (
                                        <IconLockOpen />
                                    ) : (
                                        <IconLock />
                                    )}
                                    {suspended ? t`Unsuspend` : t`Suspend`}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    variant={'destructive'}
                                    disabled={
                                        server.lifecycle ===
                                            ServerLifecycle.Deleting ||
                                        server.lifecycle ===
                                            ServerLifecycle.Migrating
                                    }
                                    onClick={() =>
                                        deletion.requestDelete(server)
                                    }
                                >
                                    <IconTrash />
                                    <Trans>Delete</Trans>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                }
            >
                {server.waitsToMoveTo && (
                    <WaitingToMove server={server} to={server.waitsToMoveTo} />
                )}
            </PageToolbar>
            {deletion.dialog}
        </>
    )
}

/** One of several servers that move one after another, before its turn. */
const WaitingToMove = ({ server, to }: { server: Server; to: string }) => {
    const leave = useLeaveMigrationQueue()
    const node = isolate(to)

    return (
        <NoticeLine
            action={
                <Button
                    variant={'outline'}
                    size={'sm'}
                    loading={leave.isPending}
                    onClick={() =>
                        leave.mutate(server.uuid, {
                            onError: error =>
                                toast.add({
                                    title: t`Couldn’t cancel the move`,
                                    description: getApiErrorReason(error),
                                    type: 'error',
                                }),
                        })
                    }
                >
                    <Trans>Cancel move</Trans>
                </Button>
            }
        >
            <Trans>Waiting for its turn to move to {node}.</Trans>
        </NoticeLine>
    )
}

export default ServerDetailToolbar
