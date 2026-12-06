import { StatusDot, type StatusTone } from '@/components/ui/Status'

type State = App.Enums.Server.PowerState

const labels: Record<State, string> = {
    running: 'Running',
    stopped: 'Stopped',
    starting: 'Starting',
    stopping: 'Stopping',
    shutting_down: 'Shutting down',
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
const PowerStateBadge = ({ state, strong, className }: Props) => (
    <StatusDot
        tone={state ? tones[state] : 'unknown'}
        strong={strong}
        className={className}
    >
        {state ? labels[state] : 'Unknown'}
    </StatusDot>
)

export default PowerStateBadge
