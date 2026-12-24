import type { PendingPowerAction } from '@/types/server'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'

import type { StatusTone } from '@/components/ui/Status'

/** What the live state endpoint says, the parts a heading reads. */
export interface HeadingState {
    powerState: string
    /** Seconds. */
    uptime: number
    pendingPowerAction?: Pick<PendingPowerAction, 'command'> | null
}

const transitions: Record<PendingPowerAction['command'], MessageDescriptor> = {
    start: msg`Starting`,
    restart: msg`Restarting`,
    shutdown: msg`Shutting down`,
    kill: msg`Stopping`,
    reset: msg`Restarting`,
    resume: msg`Resuming`,
    suspend: msg`Suspending`,
}

/** A power action on its way says more than the state it started from. */
export const describeLiveState = ({
    powerState,
    pendingPowerAction,
}: HeadingState): { tone: StatusTone; label: MessageDescriptor } => {
    if (pendingPowerAction) {
        return {
            tone: 'warning',
            label: transitions[pendingPowerAction.command],
        }
    }

    if (powerState === 'paused')
        return {
            tone: 'warning',
            label: msg({ message: 'Paused', context: 'virtual machine' }),
        }

    return powerState === 'running'
        ? { tone: 'success', label: msg`Running` }
        : { tone: 'neutral', label: msg`Stopped` }
}
