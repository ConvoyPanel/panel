import Can from '@/features/auth/components/Can.tsx'
import { useServer } from '@/features/servers/admin/api.ts'
import RestartButton, {
    useAfterRestart,
} from '@/features/servers/components/notices/RestartButton.tsx'
import ServerNoticeLines from '@/features/servers/components/notices/ServerNoticeLines.tsx'
import {
    serverStateQueries,
    useSendPowerCommand,
} from '@/features/servers/state/api.ts'
import type { Server } from '@/types/server.ts'
import { useQuery } from '@tanstack/react-query'

import { pollUntilNotFound } from '@/lib/query-client.ts'

const Restart = ({ server }: { server: Server }) => {
    const { data: state } = useQuery({
        ...serverStateQueries.detail(server.uuid),
        refetchInterval: pollUntilNotFound(2_000),
    })
    const { refetch } = useServer(server.id)
    const { mutateAsync } = useSendPowerCommand(server.uuid)
    useAfterRestart(server, state, refetch)

    return (
        <RestartButton
            name={server.name}
            state={state}
            send={() => mutateAsync('restart')}
        />
    )
}

/**
 * What about this server needs a look, under the heading of each of its admin
 * pages. The overview shows the same lines in its toolbar.
 */
const ServerNotices = ({ serverId }: { serverId: number }) => {
    const { data: server } = useServer(serverId)

    if (!server) return null

    return (
        <ServerNoticeLines
            server={server}
            isAdmin
            restart={
                <Can permission='servers.power'>
                    <Restart server={server} />
                </Can>
            }
        />
    )
}

export default ServerNotices
