import { powerConfirmation } from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { allowsPower } from '@/features/servers/lifecycle.ts'
import { isWaitingCommand } from '@/features/servers/power-state.ts'
import {
    type PowerAction,
    serverStateQueries,
    useSendPowerCommand,
} from '@/features/servers/state/api'
import { Server } from '@/types/server.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { toast } from '@/components/ui/Toast'

const actions: Record<
    PowerAction,
    {
        label: MessageDescriptor
        pending: MessageDescriptor
        toastText: MessageDescriptor
    }
> = {
    start: {
        label: msg`Start`,
        pending: msg`Starting…`,
        toastText: msg`Server queued to start`,
    },
    resume: {
        label: msg({ message: 'Resume', context: 'power action' }),
        pending: msg`Resuming…`,
        toastText: msg`Server queued to resume`,
    },
    restart: {
        label: msg`Restart`,
        pending: msg`Restarting…`,
        toastText: msg`Server queued to restart`,
    },
    shutdown: {
        label: msg`Shut down`,
        pending: msg`Shutting down…`,
        toastText: msg`Server queued to shut down`,
    },
    kill: {
        label: msg`Force off`,
        pending: msg`Stopping…`,
        toastText: msg`Server queued to be forced off`,
    },
}

interface Props {
    server: Server
}

// Rendered inside the row's actions dropdown. The menu only mounts its popup
// content while it is open, so the state query below runs on demand (when the
// menu opens) rather than polling every row in the table.
const ServerPowerActions = ({ server }: Props) => {
    const { t, i18n } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const { data: state } = useQuery(serverStateQueries.detail(server.uuid))
    const { mutateAsync } = useSendPowerCommand(server.uuid)

    const isRunning = state?.powerState === 'running'
    const isStopped = state?.powerState === 'stopped'
    const isPaused = state?.powerState === 'paused'
    const pending = state?.pendingPowerAction ?? null
    const pendingAction = pending && actions[pending.command as PowerAction]
    // Undefined (still loading), a transitional state, or a power action already
    // in flight disables everything.
    const enabled: Record<PowerAction, boolean> = {
        start: isStopped && !pending,
        resume: isPaused && !pending,
        restart: isRunning && !pending,
        shutdown: isRunning && !pending,
        // A shutdown can take minutes, and is the one thing this can cut short.
        kill:
            (isRunning || isPaused) &&
            (!pending || isWaitingCommand(pending.command)),
    }

    const offered = (Object.keys(actions) as PowerAction[]).filter(
        action => action !== (isPaused ? 'start' : 'resume')
    )

    const handlePowerAction = async (action: PowerAction) => {
        // Starting and resuming need no confirmation. The rest ask the same one the
        // server's own overview does.
        if (action === 'start' || action === 'resume') {
            try {
                await mutateAsync(action)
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
                action: () => mutateAsync(action),
                actionError: t`Power action failed`,
            }))
        ) {
            return
        }

        toast.add({
            title: i18n._(actions[action].toastText),
            type: 'success',
        })
    }

    return (
        <>
            {pending && (
                <DropdownMenuItem disabled>
                    {pendingAction
                        ? i18n._(pendingAction.pending)
                        : t`Power action in progress…`}
                </DropdownMenuItem>
            )}
            {offered.map(action => (
                <DropdownMenuItem
                    key={action}
                    variant={action === 'kill' ? 'destructive' : 'default'}
                    disabled={!enabled[action] || !allowsPower(server, action)}
                    onClick={() => handlePowerAction(action)}
                >
                    {i18n._(actions[action].label)}
                </DropdownMenuItem>
            ))}
        </>
    )
}

export default ServerPowerActions
