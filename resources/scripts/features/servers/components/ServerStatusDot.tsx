import {
    powerStateLabels,
    powerStateTones,
} from '@/features/servers/components/PowerStateBadge.tsx'
import { describeLiveState } from '@/features/servers/components/live-state.ts'
import type { HeadingState } from '@/features/servers/components/live-state.ts'
import { serverQueries } from '@/features/servers/detail/api.ts'
import { isUsable, lifecycleLabels } from '@/features/servers/lifecycle.ts'
import { serverStateQueries } from '@/features/servers/state/api.ts'
import type { Server } from '@/types/server.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg } from '@lingui/core/macro'
import { useLingui } from '@lingui/react/macro'
import { type UseQueryOptions, useQuery } from '@tanstack/react-query'

import { StatusDot, type StatusTone } from '@/components/ui/Status'

/** The overview reads the live state every 2 seconds. An older one isn't live. */
const LIVE_FOR = 5_000

const describe = (
    server: Server,
    live: HeadingState | undefined
): { tone: StatusTone; label: MessageDescriptor } => {
    if (!isUsable(server.lifecycle)) {
        return {
            tone: server.lifecycle.endsWith('_failed') ? 'danger' : 'info',
            label: lifecycleLabels[server.lifecycle],
        }
    }
    if (server.suspendedAt) return { tone: 'warning', label: msg`Suspended` }
    if (live) return describeLiveState(live)
    if (!server.powerState) return { tone: 'unknown', label: msg`Unknown` }

    return {
        tone: powerStateTones[server.powerState],
        label: powerStateLabels[server.powerState],
    }
}

interface Props {
    server: Server
    /** Which of the two overviews to share a live reading with. */
    isAdmin?: boolean
}

/**
 * A server's state as the dot alone, for a phone's top bar. It costs no
 * request: the state comes with the server, and from the overview while that
 * reads it live, so the dot and the heading never disagree.
 */
const ServerStatusDot = ({ server, isAdmin = false }: Props) => {
    const { i18n } = useLingui()
    const state = isAdmin
        ? serverStateQueries.detail(server.uuid)
        : serverQueries.state(server.uuid)
    const { data, dataUpdatedAt } = useQuery({
        ...(state as UseQueryOptions<HeadingState>),
        enabled: false,
        refetchInterval: false,
    })
    const isLive = Date.now() - dataUpdatedAt < LIVE_FOR
    const { tone, label } = describe(server, isLive ? data : undefined)

    return (
        <StatusDot tone={tone}>
            <span className={'sr-only'}>{i18n._(label)}</span>
        </StatusDot>
    )
}

export default ServerStatusDot
