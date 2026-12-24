import { useServerState } from '@/features/servers/detail/api.ts'

/**
 * Whether there is a guest to open a console on. `checking` until the first
 * reading arrives; a console may be tried then, it just can't be explained yet.
 */
export type Readiness =
    | 'checking'
    | 'running'
    | 'starting'
    | 'off'
    | 'node-unreachable'
    /** The panel has no console for it: suspended, being worked on or gone. */
    | 'refused'

const starts = ['start', 'restart', 'reset', 'resume']

const useReadiness = (
    serverUuid: string
): { readiness: Readiness; refusal: Error | null } => {
    const { data: state, isUnknown, refusal } = useServerState(serverUuid)

    const readiness = (): Readiness => {
        if (refusal) return 'refused'
        if (isUnknown) return 'node-unreachable'
        if (!state) return 'checking'
        if (state.powerState === 'running') return 'running'

        const pending = state.pendingPowerAction?.command

        return pending && starts.includes(pending) ? 'starting' : 'off'
    }

    return { readiness: readiness(), refusal }
}

export default useReadiness
