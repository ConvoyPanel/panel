import { useServer } from '@/features/servers/admin/api.ts'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import ServerFlagNotice from '@/features/servers/components/admin/detail/ServerFlagNotice.tsx'
import SuspendServerDialog from '@/features/servers/components/admin/detail/SuspendServerDialog.tsx'
import SuspendedNotice from '@/features/servers/components/admin/detail/SuspendedNotice.tsx'
import useServerDeletion from '@/features/servers/components/admin/use-server-deletion.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    PowerMenuItems,
    phonePowerActions,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { useAfterRestart } from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import {
    type ServerStateData,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconDots, IconLock, IconTrash } from '@tabler/icons-react'
import { useNavigate } from '@tanstack/react-router'
import { useState } from 'react'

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
 * down (Start once stopped), and a ⋯ menu with Force off, Suspend and Delete.
 * What needs a look is on the left, with Unsuspend for a suspended server. On a phone Restart and Shut down are
 * in the ⋯ menu too, so the row fits.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const power = useSendPowerCommand(server.uuid)
    const [isSuspending, setSuspending] = useState(false)
    const { refetch } = useServer(server.id)
    useAfterRestart(server, state, refetch)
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
    const isRestartNeeded = server.pendingChanges.length > 0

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
                            isRestartNeeded={isRestartNeeded}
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
                                    isRestartNeeded={isRestartNeeded}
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
                                {!server.suspendedAt && (
                                    <DropdownMenuItem
                                        variant={'destructive'}
                                        disabled={deleting}
                                        onClick={() => setSuspending(true)}
                                    >
                                        <IconLock />
                                        <Trans>Suspend</Trans>
                                    </DropdownMenuItem>
                                )}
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
                <ServerNoticeLines server={server} isAdmin>
                    <SuspendedNotice server={server} />
                    {!server.isGuestMissing && (
                        <ServerFlagNotice server={server} />
                    )}
                </ServerNoticeLines>
            </PageToolbar>
            <SuspendServerDialog
                server={server}
                open={isSuspending}
                onOpenChange={setSuspending}
            />
            {deletion.dialog}
        </>
    )
}

export default ServerDetailToolbar
