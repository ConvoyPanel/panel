import PageLink from '@/features/auth/components/PageLink.tsx'
import { nodeGuestsQuery } from '@/features/nodes/guests.ts'
import { Plural, Trans } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/Alert'

/** Servers named in the notice; more than that and it counts the rest. */
const MAX_NAMED = 10

/**
 * The node answers, but doesn't have the VMs of these servers. Usually it was
 * reinstalled, so it names all of them in one place.
 */
const MissingGuestsNotice = ({ nodeId }: { nodeId: number }) => {
    const { data } = useQuery(nodeGuestsQuery(nodeId))
    const missing = data?.missing ?? []

    if (missing.length === 0) {
        return null
    }

    const rest = missing.length - MAX_NAMED

    return (
        <Alert variant={'destructive'}>
            <AlertTitle>
                <Plural
                    value={missing.length}
                    one={'# server has no VM on this node anymore'}
                    other={'# servers have no VM on this node anymore'}
                />
            </AlertTitle>
            <AlertDescription>
                <p>
                    <Trans>
                        Open each one to restore a backup or delete it.
                    </Trans>
                </p>
                <ul className={'mt-1.5 flex flex-wrap gap-x-4 gap-y-1'}>
                    {missing.slice(0, MAX_NAMED).map(server => (
                        <li key={server.serverId} className={'min-w-0'}>
                            <PageLink
                                to={'/admin/servers/$serverId'}
                                params={{ serverId: String(server.serverId) }}
                                className={
                                    'text-foreground underline underline-offset-2'
                                }
                            >
                                <bdi>{server.serverName}</bdi>
                            </PageLink>{' '}
                            <span className={'tabular-nums'}>
                                ({server.vmid})
                            </span>
                        </li>
                    ))}
                    {rest > 0 && (
                        <li>
                            <Trans>and {rest} more</Trans>
                        </li>
                    )}
                </ul>
            </AlertDescription>
        </Alert>
    )
}

export default MissingGuestsNotice
