import {
    type PowerAction,
    type ServerStateData,
    serverStateQueries,
} from '@/features/servers/state/api'
import { Server } from '@/types/server.ts'
import { isolate } from '@/utils/bidi.ts'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerController'
import { IconChevronDown } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'

import { apiFetch } from '@/lib/api'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/DropdownMenu'
import { toast } from '@/components/ui/Toast'

const sendPowerCommandRoute =
    ServerController.sendPowerCommand['/api/admin/servers/{server}/power']

const labels: Record<PowerAction, string> = {
    start: 'Start',
    restart: 'Restart',
    shutdown: 'Shut down',
    kill: 'Kill',
}

const pastTense: Record<PowerAction, string> = {
    start: 'started',
    restart: 'restarted',
    shutdown: 'shut down',
    kill: 'killed',
}

/** What each action loses on a server that's running. */
const warnings: Partial<Record<PowerAction, string>> = {
    restart: "Anything on them that isn't saved is lost.",
    shutdown: "Anything on them that isn't saved is lost.",
    kill: "Kill cuts the power without shutting down. Anything on them that isn't saved is lost.",
}

type SkipReason = 'state' | 'busy' | 'unknown'

/**
 * Why `action` can't be sent to a server in `state`, or null when it can.
 * Start needs a stopped server and the rest a running one, as on a single
 * server's menu: Proxmox refuses the others ("VM 100 not running").
 */
const skipReason = (
    action: PowerAction,
    state: ServerStateData | undefined
): SkipReason | null => {
    if (!state) return 'unknown'
    if (state.pendingPowerAction) return 'busy'

    const needed = action === 'start' ? 'stopped' : 'running'

    return state.powerState === needed ? null : 'state'
}

/** "db-1", "db-1 and web-2", "db-1, web-2 and web-3", then a count. */
const listNames = (servers: Server[]) => {
    if (servers.length > 3) return `${servers.length} servers`

    const names = servers.map(server => server.name)
    const last = names.pop()

    return names.length ? `${names.join(', ')} and ${last}` : `${last}`
}

/** "Skipping db-1 and web-2, which aren't running." */
const skipSentence = (
    action: PowerAction,
    reason: SkipReason,
    servers: Server[]
) => {
    const one = servers.length === 1
    const names = listNames(servers)

    switch (reason) {
        case 'state':
            return `Skipping ${names}, which ${one ? "isn't" : "aren't"} ${action === 'start' ? 'stopped' : 'running'}.`
        case 'busy':
            return `Skipping ${names}, which already ${one ? 'has' : 'have'} a power action in progress.`
        case 'unknown':
            return `Skipping ${names}, whose state couldn't be read.`
    }
}

const serverCount = (servers: Server[]) =>
    servers.length === 1 ? servers[0].name : `${servers.length} servers`

interface Props {
    servers: Server[]
    onDone?: () => void
}

/**
 * Power controls in the server list's selection bar. Each selected server's
 * state is read first, and the action goes only to the servers it applies
 * to; the confirmation names the ones it skips.
 */
const ServerBulkPowerActions = ({ servers, onDone }: Props) => {
    const confirm = useConfirmationStore(state => state.confirm)
    const queryClient = useQueryClient()
    const [pending, setPending] = useState(false)

    const run = async (action: PowerAction) => {
        setPending(true)
        const states = await Promise.all(
            servers.map(server =>
                queryClient
                    .fetchQuery({
                        ...serverStateQueries.detail(server.uuid),
                        staleTime: 0,
                    })
                    .catch(() => undefined)
            )
        )
        setPending(false)

        const targets: Server[] = []
        const skipped: Record<SkipReason, Server[]> = {
            state: [],
            busy: [],
            unknown: [],
        }

        servers.forEach((server, i) => {
            const reason = skipReason(action, states[i])

            if (reason) skipped[reason].push(server)
            else targets.push(server)
        })

        const skipSentences = (Object.keys(skipped) as SkipReason[])
            .filter(reason => skipped[reason].length > 0)
            .map(reason => (
                <p key={reason}>
                    {skipSentence(action, reason, skipped[reason])}
                </p>
            ))

        const confirmed = await confirm(
            targets.length > 0
                ? {
                      title: `${labels[action]} ${serverCount(targets)}?`,
                      description:
                          warnings[action] || skipSentences.length ? (
                              <>
                                  {warnings[action] && (
                                      <p>{warnings[action]}</p>
                                  )}
                                  {skipSentences}
                              </>
                          ) : undefined,
                      confirmText: labels[action],
                      ...(action === 'kill' && {
                          confirmButton: { variant: 'destructive' },
                      }),
                      placement: 'center',
                  }
                : {
                      title: `None of these servers can be ${pastTense[action]}`,
                      description: <>{skipSentences}</>,
                      confirmText: labels[action],
                      cancelText: 'Close',
                      confirmButton: { disabled: true },
                      placement: 'center',
                  }
        )
        setTimeout(() => {
            document.body.style.pointerEvents = 'auto'
        }, 1000)
        if (!confirmed || targets.length === 0) return

        setPending(true)
        const results = await Promise.allSettled(
            targets.map(server =>
                apiFetch(sendPowerCommandRoute(server.uuid), {
                    body: { command: action },
                })
            )
        )
        setPending(false)

        targets.forEach(server =>
            queryClient.invalidateQueries({
                queryKey: serverStateQueries.all(server.uuid),
            })
        )

        const failed = targets.filter(
            (_, i) => results[i].status === 'rejected'
        )
        const verb = labels[action].toLowerCase()

        if (failed.length) {
            toast.add({
                title:
                    failed.length === 1
                        ? `Couldn't ${verb} ${isolate(failed[0].name)}`
                        : `Couldn't ${verb} ${failed.length} of ${targets.length} servers`,
                type: 'error',
            })
        } else {
            toast.add({
                title: `${labels[action]} queued for ${serverCount(targets)}`,
                type: 'success',
            })
        }
        onDone?.()
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant='outline' loading={pending}>
                    Power
                    <IconChevronDown className='size-4' />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='start'>
                {(Object.keys(labels) as PowerAction[]).map(action => (
                    <DropdownMenuItem key={action} onClick={() => run(action)}>
                        {labels[action]}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default ServerBulkPowerActions
