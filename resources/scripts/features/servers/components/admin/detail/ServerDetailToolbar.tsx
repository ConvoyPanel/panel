import { useUnflagServer } from '@/features/servers/admin/api.ts'
import MigrateServerModal from '@/features/servers/components/admin/detail/MigrateServerModal.tsx'
import PowerButtons, {
    KillMenuItem,
    type PowerAction,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import {
    type ServerStateData,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import type { Server } from '@/types/server.ts'
import { IconDots, IconFlagOff } from '@tabler/icons-react'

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
 * down (Start once stopped), and a ⋯ menu with Clear flag and Kill.
 */
const ServerDetailToolbar = ({ server, state, unknown }: Props) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const power = useSendPowerCommand(server.uuid)
    const unflag = useUnflagServer()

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

    const powerState = unknown ? undefined : state?.powerState
    const busy =
        state?.pendingPowerAction?.command ??
        (power.isPending ? power.variables : undefined)

    return (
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
                        <DropdownMenuContent align={'end'} className={'w-48'}>
                            {server.flaggedAt && (
                                <>
                                    <DropdownMenuItem
                                        disabled={unflag.isPending}
                                        onClick={clearFlag}
                                    >
                                        <IconFlagOff />
                                        Clear flag
                                    </DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                </>
                            )}
                            <KillMenuItem
                                powerState={powerState}
                                busy={busy}
                                onAction={onAction}
                            />
                        </DropdownMenuContent>
                    </DropdownMenu>
                </>
            }
        />
    )
}

export default ServerDetailToolbar
