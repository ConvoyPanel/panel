import {
    type PowerAction,
    powerConfirmation,
} from '@/features/servers/components/client/Overview/PowerButtons.tsx'
import { canForce } from '@/features/servers/power-state.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { useEffect, useRef } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { toast } from '@/components/ui/Toast'

interface Options {
    name: string
    state: Parameters<typeof canForce>[0]
    send: (action: PowerAction) => Promise<unknown>
}

/**
 * Sends a power action once it's confirmed; starting or resuming a
 * server needs no confirmation. Resolves `true` when it was sent.
 */
const usePowerActions = ({ name, state, send }: Options) => {
    const confirm = useConfirmationStore(store => store.confirm)
    const stateRef = useRef(state)

    useEffect(() => {
        stateRef.current = state
    })

    return async (action: PowerAction): Promise<boolean> => {
        if (action !== 'start' && action !== 'resume') {
            return confirm({
                ...powerConfirmation(action, name),
                // The confirmation can stay open for longer than the restart
                // it is about.
                action: () =>
                    action === 'reset' && !canForce(stateRef.current)
                        ? undefined
                        : send(action),
                actionError: t`Power action failed`,
            })
        }

        try {
            await send(action)

            return true
        } catch (e) {
            toast.add({
                title: t`Power action failed`,
                description: getApiErrorReason(e),
                type: 'error',
            })

            return false
        }
    }
}

export default usePowerActions
