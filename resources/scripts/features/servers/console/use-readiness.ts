import { useServer, useServerState } from '@/features/servers/detail/api.ts'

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

const starts = ['start', 'restart', 'reset', 'resume']

const useReadiness = (serverUuid: string): Readiness => {
    const { data: server } = useServer(serverUuid)
    const { data: state, isUnknown } = useServerState(serverUuid)

    if (isUnknown || server?.isNodeUnreachable) return 'node-unreachable'
    if (!state) return 'checking'
    if (state.powerState === 'running') return 'running'

    const pending = state.pendingPowerAction?.command

    return pending && starts.includes(pending) ? 'starting' : 'off'
}

export default useReadiness
