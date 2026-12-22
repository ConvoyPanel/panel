import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'

import { StatusDot, type StatusTone } from '@/components/ui/Status'

type State = App.Enums.Server.PowerState

const labels: Record<State, MessageDescriptor> = {
    running: msg`Running`,
    stopped: msg`Stopped`,
    starting: msg`Starting`,
    stopping: msg`Stopping`,
    shutting_down: msg`Shutting down`,
}

const tones: Record<State, StatusTone> = {
    running: 'success',
    stopped: 'neutral',
    starting: 'warning',
    stopping: 'warning',
    shutting_down: 'warning',
}

interface Props {
    /** null means the poller has nothing to say, not that the guest is off. */
    state: State | null
    /** See `StatusDot`'s `strong`. */
    strong?: boolean
    className?: string
}

/** A guest's power state: live state, so a dot and its label. */
const PowerStateBadge = ({ state, strong, className }: Props) => {
    const { t, i18n } = useLingui()

    return (
        <StatusDot
            tone={state ? tones[state] : 'unknown'}
            strong={strong}
            className={className}
        >
            {state ? i18n._(labels[state]) : t`Unknown`}
        </StatusDot>
    )
}

export default PowerStateBadge
