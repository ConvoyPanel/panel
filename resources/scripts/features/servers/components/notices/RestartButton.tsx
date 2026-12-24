import { powerConfirmation } from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import type { Server } from '@/types/server.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useEffect, useEffectEvent } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'

/** The parts of a state reading that change when the server restarts. */
interface Reading {
    powerState: string
    pendingPowerAction?: { command: string } | null
    lastPowerAction?: { requestedAt: string } | null
}

/**
 * Reads the server again when it has restarted, so that the notice about what
 * waits for one goes with the restart and not at the next poll.
 */
export const useAfterRestart = (
    server: Pick<Server, 'pendingChanges'> | undefined,
    state: Reading | undefined,
    refetch: () => Promise<unknown>
) => {
    const onChange = useEffectEvent(() => {
        if (server && server.pendingChanges.length > 0) void refetch()
    })
    const powerState = state?.powerState
    const finished = state?.lastPowerAction?.requestedAt

    useEffect(() => {
        if (powerState !== undefined) onChange()
    }, [powerState, finished])
}

interface Props {
    name: string
    state: Reading | undefined
    send: () => Promise<unknown>
}

/** Restart beside its notice, on the pages whose toolbar doesn't have it. */
const RestartButton = ({ name, state, send }: Props) => {
    const { t } = useLingui()
    const confirm = useConfirmationStore(store => store.confirm)
    const busy = state?.pendingPowerAction?.command

    return (
        <Button
            variant={'outline'}
            size={'sm'}
            holdWidth={false}
            loading={busy === 'restart'}
            pendingLabel={t`Restarting`}
            disabled={state?.powerState !== 'running' || !!busy}
            onClick={() =>
                confirm({
                    ...powerConfirmation('restart', name),
                    action: send,
                    actionError: t`Power action failed`,
                })
            }
        >
            <Trans>Restart</Trans>
        </Button>
    )
}

export default RestartButton
