import RestartButton, {
    useAfterRestart,
} from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import {
    sendPowerCommand,
    useServer,
    useServerState,
} from '@/features/servers/detail/api.ts'
import { usePowerActionToast } from '@/features/servers/detail/use-power-action-toast.ts'
import type { Server } from '@/types/server.ts'
import { useState } from 'react'

/** The progress of a restart from here, on a page without the power buttons. */
const RestartToast = () => {
    usePowerActionToast()

    return null
}

const Restart = ({ server }: { server: Server }) => {
    const { data: state } = useServerState(server.uuid)
    const { refetch } = useServer(server.uuid)
    useAfterRestart(server, state, refetch)

    if (!server.permissions.includes('power.restart')) return null

    return (
        <RestartButton
            name={server.name}
            state={state}
            send={() => sendPowerCommand(server.uuid, 'restart')}
        />
    )
}

/**
 * What about this server needs a look, under the heading of each of its pages.
 * The overview shows the same lines in its toolbar.
 */
const ServerNotices = ({ className }: { className?: string }) => {
    const { data: server } = useServer()
    const waits = (server?.pendingChanges.length ?? 0) > 0
    // The toast outlives the notice, which goes when the restart is done.
    const [hasWaited, setHasWaited] = useState(waits)
    if (waits && !hasWaited) setHasWaited(true)

    if (!server) return null

    return (
        <>
            <ServerNoticeLines
                server={server}
                className={className}
                restart={<Restart server={server} />}
            />
            {hasWaited && <RestartToast />}
        </>
    )
}

export default ServerNotices
