import { useServerState } from '@/features/servers/detail/api.ts'
import { isStarting } from '@/features/servers/power-state.ts'

/**
 * Whether there is a guest to open a console on. `checking` until the first
 * reading arrives; a console may be tried then, it just can't be explained yet.
 */
export type Readiness =
    | 'checking'
    | 'running'
    /** Also while it still shuts down for a restart. */
    | 'starting'
    | 'off'
    | 'node-unreachable'
    /** The panel has no console for it: suspended, being worked on or gone. */
    | 'refused'

const useReadiness = (
    serverUuid: string
): { readiness: Readiness; refusal: Error | null } => {
    const { data: state, isUnknown, refusal } = useServerState(serverUuid)

    const readiness = (): Readiness => {
        if (refusal) return 'refused'
        if (isUnknown) return 'node-unreachable'
        if (!state) return 'checking'
        if (isStarting(state)) return 'starting'

        // A paused one has a screen too.
        return state.powerState === 'stopped' ? 'off' : 'running'
    }

    return { readiness: readiness(), refusal }
}

export default useReadiness
