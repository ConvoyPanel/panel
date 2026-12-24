import { monthlyBandwidth } from '@/features/bandwidth/monthly-bandwidth.ts'
import { useServerState } from '@/features/servers/detail/api.ts'
import { isUsable, mustStayOff } from '@/features/servers/lifecycle.ts'
import { describePendingChanges } from '@/features/servers/pending-changes.ts'
import type { Server } from '@/types/server.ts'
import { Trans } from '@lingui/react/macro'
import type { ReactNode } from 'react'

import { NoticeLine, NoticeList } from '@/components/ui/Notice'

import NodeUnreachableNotice from './NodeUnreachableNotice.tsx'

interface Props {
    server: Server
    /** For an administrator, who can open the node. */
    isAdmin?: boolean
    /** The Restart button, on a page that has none of its own. */
    restart?: ReactNode
    className?: string
    /** Lines that only one page has, before the others. */
    children?: ReactNode
}

/** It can be shut down, and then it stays off until the move is finished. */
const KeptOff = ({ uuid }: { uuid: string }) => {
    const { data: state, isPending } = useServerState(uuid)

    if (isPending) return null

    return (
        <NoticeLine>
            {state?.powerState === 'running' ? (
                <Trans>
                    This server can't be restarted right now. Contact your
                    provider.
                </Trans>
            ) : (
                <Trans>
                    This server can't be started right now. Contact your
                    provider.
                </Trans>
            )}
        </NoticeLine>
    )
}

/**
 * Whatever about a server needs a look, one line each, the worst first. The
 * same lines on every page of it, for the customer and in the admin area.
 */
const ServerNoticeLines = ({
    server,
    isAdmin = false,
    restart,
    className,
    children,
}: Props) => {
    const isInUse = isUsable(server.lifecycle) && !server.suspendedAt
    const isUnavailable = server.isGuestUnrecognized && !isAdmin
    const hasItsVm =
        isInUse && !server.isGuestMissing && !server.isGuestUnrecognized
    const isKeptOff = hasItsVm && mustStayOff(server)
    const bandwidth = isInUse ? monthlyBandwidth(server).notice : null
    // Not while a restart is refused.
    const changes =
        hasItsVm && !isKeptOff && server.pendingChanges.length > 0
            ? describePendingChanges(server)
            : null

    return (
        <NoticeList className={className}>
            {/* An administrator reads why, in `ServerFlagNotice`. */}
            {isUnavailable && (
                <NoticeLine>
                    <Trans>
                        This server isn't available. Contact your provider.
                    </Trans>
                </NoticeLine>
            )}
            {/* And here how to finish the move. */}
            {isKeptOff && !isAdmin && <KeptOff uuid={server.uuid} />}
            {children}
            {server.isNodeUnreachable &&
                !server.isGuestMissing &&
                !isUnavailable && (
                    <NodeUnreachableNotice
                        nodeId={isAdmin ? server.nodeId : undefined}
                    />
                )}
            {bandwidth && <NoticeLine>{bandwidth}</NoticeLine>}
            {changes && (
                <NoticeLine action={restart}>
                    <Trans>Restart to apply the new {changes}.</Trans>
                </NoticeLine>
            )}
        </NoticeList>
    )
}

export default ServerNoticeLines
