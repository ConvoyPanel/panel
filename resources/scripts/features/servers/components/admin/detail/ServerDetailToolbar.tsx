import {
    useSetServerSuspension,
    useUnflagServer,
} from '@/features/servers/admin/api.ts'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    PowerMenuItems,
    phonePowerActions,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { isClearableFlag } from '@/features/servers/flag-copy.ts'
import {
    type ServerStateData,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { cn } from '@/utils'
import {
    IconDots,
    IconFlagOff,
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
import { PageToolbar } from '@/components/ui/PageToolbar'
import { toast } from '@/components/ui/Toast'

const sent: Record<PowerAction, string> = {
    start: 'Starting',
    restart: 'Restarting',
    shutdown: 'Shutting down',
    kill: 'Stopping',
}

interface Props {
    server: Server
    state: ServerStateData | undefined
    /** The state could not be read, which disables the power buttons. */
    unknown: boolean
}

/**
 * The admin overview's actions, under the heading: Migrate, Restart and Shut
 * down (Start once stopped), and a ⋯ menu with Clear flag, Kill, Suspend
 * (Unsuspend once suspended) and Delete. On a phone Restart and Shut down are
 * in the ⋯ menu too, so the row fits.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const power = useSendPowerCommand(server.uuid)
    const unflag = useUnflagServer()
    const suspension = useSetServerSuspension()
    const navigate = useNavigate()
    const deletion = useServerDeletion({
        // The server is gone or going; the list shows which.
        onDeleted: () => void navigate({ to: '/admin/servers' }),
    })

    const onAction = async (action: PowerAction) => {
        if (!(await confirm(powerConfirmation(action, server.name)))) return

        try {
            await power.mutateAsync(action)
            toast.add({
                title: `${sent[action]} ${server.name}`,
                type: 'success',
            })
        } catch {
            toast.add({ title: 'Power action failed', type: 'error' })
        }
    }

    const clearFlag = () =>
        unflag.mutate(server.uuid, {
            onSuccess: () =>
                toast.add({ title: 'Flag cleared', type: 'success' }),
            onError: () =>
                toast.add({ title: "Couldn't clear the flag", type: 'error' }),
        })

    const suspended = !!server.suspendedAt

    // The API force-stops the guest on suspend and starts it on unsuspend,
    // so the confirmation says so.
    const toggleSuspension = async () => {
        const ok = await confirm(
            suspended
                ? {
                      title: `Unsuspend ${server.name}?`,
                      description:
                          'The server starts and its owner can use it again.',
                      confirmText: 'Unsuspend',
                  }
                : {
                      title: `Suspend ${server.name}?`,
                      description:
                          "The server is stopped without shutting down, and its owner can't use it until it's unsuspended. Anything on it that isn't saved is lost.",
                      confirmText: 'Suspend',
                      confirmButton: { variant: 'destructive' },
                  }
        )
        if (!ok) return

        try {
            await suspension.mutateAsync({
                uuid: server.uuid,
                suspended: !suspended,
            })
            toast.add({
                title: `${suspended ? 'Unsuspended' : 'Suspended'} ${server.name}`,
                type: 'success',
            })
        } catch {
            toast.add({
                title: suspended
                    ? "Couldn't unsuspend the server"
                    : "Couldn't suspend the server",
                type: 'error',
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
    // Placement flags clear themselves once fixed, and the API refuses to
    // clear them by hand, so only a flag an operator decides gets the item.
    const clearable = !!server.flagReason && isClearableFlag(server.flagReason)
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
                                    aria-label={'More actions'}
                                >
                                    <IconDots />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                align={'end'}
                                className={'w-48'}
                            >
                                {clearable && (
                                    <DropdownMenuItem
                                        disabled={unflag.isPending}
                                        onClick={clearFlag}
                                    >
                                        <IconFlagOff />
                                        Clear flag
                                    </DropdownMenuItem>
                                )}
                                {clearable && phonePower && (
                                    <DropdownMenuSeparator
                                        className={'sm:hidden'}
                                    />
                                )}
                                <PowerMenuItems
                                    powerState={powerState}
                                    busy={busy}
                                    allowed={() => true}
                                    onAction={onAction}
                                />
                                {(clearable || phonePower) && (
                                    <DropdownMenuSeparator
                                        className={cn(
                                            !clearable && 'sm:hidden'
                                        )}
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
                                    {suspended ? 'Unsuspend' : 'Suspend'}
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    variant={'destructive'}
                                    disabled={
                                        server.lifecycle ===
                                        ServerLifecycle.Deleting
                                    }
                                    onClick={() =>
                                        deletion.requestDelete(server)
                                    }
                                >
                                    <IconTrash />
                                    Delete
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                }
            />
            {deletion.dialog}
        </>
    )
}

export default ServerDetailToolbar
