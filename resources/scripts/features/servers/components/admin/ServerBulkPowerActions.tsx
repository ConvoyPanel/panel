import { refreshListsOncePowered } from '@/features/servers/admin/api.ts'
import { allowsPower } from '@/features/servers/lifecycle.ts'
import { isWaitingCommand } from '@/features/servers/power-state.ts'
import { listServerNames } from '@/features/servers/server-names.ts'
import {
    type PowerAction as ServerPowerAction,
    type ServerStateData,
    serverStateQueries,
} from '@/features/servers/state/api'
import { Server } from '@/types/server.ts'
import { settleInTurn } from '@/utils/batches.ts'
import { isolate } from '@/utils/bidi.ts'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerController'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural, t } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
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

type PowerAction = Exclude<ServerPowerAction, 'resume'>

const labels: Record<PowerAction, MessageDescriptor> = {
    start: msg`Start`,
    restart: msg`Restart`,
    shutdown: msg`Shut down`,
    kill: msg`Force off`,
}

/** The confirmation's title when none of the selected servers can be sent the action. */
const noneTitles: Record<PowerAction, MessageDescriptor> = {
    start: msg`None of these servers can be started`,
    restart: msg`None of these servers can be restarted`,
    shutdown: msg`None of these servers can be shut down`,
    kill: msg`None of these servers can be forced off`,
}

/** What each action loses on a server that's running. */
const warnings: Partial<Record<PowerAction, MessageDescriptor>> = {
    restart: msg`Anything on them that isn't saved is lost.`,
    shutdown: msg`Anything on them that isn't saved is lost.`,
    kill: msg`This cuts the power without shutting down. Anything on them that isn't saved is lost.`,
}

type SkipReason = 'lifecycle' | 'state' | 'busy' | 'unknown'

/**
 * Why `action` can't be sent to a server in `state`, or null when it can.
 * Start needs a stopped server and the rest a running one, as on a single
 * server's menu: Proxmox refuses the others ("VM 100 not running").
 */
const skipReason = (
    action: PowerAction,
    server: Server,
    state: ServerStateData | undefined
): SkipReason | null => {
    if (!allowsPower(server, action)) return 'lifecycle'
    if (!state) return 'unknown'
    // A shutdown that takes long is what Force off is for.
    if (
        state.pendingPowerAction &&
        !(
            action === 'kill' &&
            isWaitingCommand(state.pendingPowerAction.command)
        )
    ) {
        return 'busy'
    }

    const needed = action === 'start' ? 'stopped' : 'running'

    return state.powerState === needed ? null : 'state'
}

/** "db-1", "db-1 and web-2", "db-1, web-2 and web-3". */
const listNames = (servers: Server[]) => {
    const [first = '', second = '', third = ''] = servers.map(server =>
        isolate(server.name)
    )

    if (!second) return first

    return third
        ? t`${first}, ${second} and ${third}`
        : t`${first} and ${second}`
}

/**
 * "Skipping db-1 and web-2, which aren't running.", with a count in place of
 * the names past three.
 */
const skipSentence = (
    action: PowerAction,
    reason: SkipReason,
    servers: Server[]
) => {
    const count = servers.length
    const names = count > 3 ? null : listNames(servers)

    switch (reason) {
        case 'lifecycle':
            return names === null
                ? plural(count, {
                      one: "Skipping # server, which isn't ready.",
                      other: "Skipping # servers, which aren't ready.",
                  })
                : plural(count, {
                      one: `Skipping ${names}, which isn't ready.`,
                      other: `Skipping ${names}, which aren't ready.`,
                  })
        case 'state':
            if (action === 'start') {
                return names === null
                    ? plural(count, {
                          one: "Skipping # server, which isn't stopped.",
                          other: "Skipping # servers, which aren't stopped.",
                      })
                    : plural(count, {
                          one: `Skipping ${names}, which isn't stopped.`,
                          other: `Skipping ${names}, which aren't stopped.`,
                      })
            }

            return names === null
                ? plural(count, {
                      one: "Skipping # server, which isn't running.",
                      other: "Skipping # servers, which aren't running.",
                  })
                : plural(count, {
                      one: `Skipping ${names}, which isn't running.`,
                      other: `Skipping ${names}, which aren't running.`,
                  })
        case 'busy':
            return names === null
                ? plural(count, {
                      one: 'Skipping # server, which already has a power action in progress.',
                      other: 'Skipping # servers, which already have a power action in progress.',
                  })
                : plural(count, {
                      one: `Skipping ${names}, which already has a power action in progress.`,
                      other: `Skipping ${names}, which already have a power action in progress.`,
                  })
        case 'unknown':
            return names === null
                ? plural(count, {
                      one: "Skipping # server, whose state couldn't be read.",
                      other: "Skipping # servers, whose state couldn't be read.",
                  })
                : t`Skipping ${names}, whose state couldn't be read.`
    }
}

const confirmTitle = (action: PowerAction, servers: Server[]) => {
    const count = servers.length
    const name = count === 1 ? isolate(servers[0].name) : null

    switch (action) {
        case 'start':
            return name === null
                ? plural(count, {
                      one: 'Start # server?',
                      other: 'Start # servers?',
                  })
                : t`Start ${name}?`
        case 'restart':
            return name === null
                ? plural(count, {
                      one: 'Restart # server?',
                      other: 'Restart # servers?',
                  })
                : t`Restart ${name}?`
        case 'shutdown':
            return name === null
                ? plural(count, {
                      one: 'Shut down # server?',
                      other: 'Shut down # servers?',
                  })
                : t`Shut down ${name}?`
        case 'kill':
            return name === null
                ? plural(count, {
                      one: 'Force off # server?',
                      other: 'Force off # servers?',
                  })
                : t`Force off ${name}?`
    }
}

const queuedTitle = (action: PowerAction, servers: Server[]) => {
    const count = servers.length
    const name = count === 1 ? isolate(servers[0].name) : null

    switch (action) {
        case 'start':
            return name === null
                ? plural(count, {
                      one: 'Start queued for # server',
                      other: 'Start queued for # servers',
                  })
                : t`Start queued for ${name}`
        case 'restart':
            return name === null
                ? plural(count, {
                      one: 'Restart queued for # server',
                      other: 'Restart queued for # servers',
                  })
                : t`Restart queued for ${name}`
        case 'shutdown':
            return name === null
                ? plural(count, {
                      one: 'Shut down queued for # server',
                      other: 'Shut down queued for # servers',
                  })
                : t`Shut down queued for ${name}`
        case 'kill':
            return name === null
                ? plural(count, {
                      one: 'Force off queued for # server',
                      other: 'Force off queued for # servers',
                  })
                : t`Force off queued for ${name}`
    }
}

const failedTitle = (action: PowerAction, failed: Server[], total: number) => {
    const count = failed.length
    const name = count === 1 ? isolate(failed[0].name) : null

    switch (action) {
        case 'start':
            return name === null
                ? plural(total, {
                      one: `Couldn't start ${count} of # server`,
                      other: `Couldn't start ${count} of # servers`,
                  })
                : t`Couldn't start ${name}`
        case 'restart':
            return name === null
                ? plural(total, {
                      one: `Couldn't restart ${count} of # server`,
                      other: `Couldn't restart ${count} of # servers`,
                  })
                : t`Couldn't restart ${name}`
        case 'shutdown':
            return name === null
                ? plural(total, {
                      one: `Couldn't shut down ${count} of # server`,
                      other: `Couldn't shut down ${count} of # servers`,
                  })
                : t`Couldn't shut down ${name}`
        case 'kill':
            return name === null
                ? plural(total, {
                      one: `Couldn't force off ${count} of # server`,
                      other: `Couldn't force off ${count} of # servers`,
                  })
                : t`Couldn't force off ${name}`
    }
}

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
    const { i18n } = useLingui()
    const confirm = useConfirmationStore(state => state.confirm)
    const queryClient = useQueryClient()
    const [pending, setPending] = useState(false)

    const run = async (action: PowerAction) => {
        setPending(true)
        const states = await settleInTurn(servers, server =>
            queryClient.fetchQuery({
                ...serverStateQueries.detail(server.uuid),
                staleTime: 0,
            })
        )
        setPending(false)

        const targets: Server[] = []
        const skipped: Record<SkipReason, Server[]> = {
            lifecycle: [],
            state: [],
            busy: [],
            unknown: [],
        }

        servers.forEach((server, i) => {
            const state = states[i]
            const reason = skipReason(
                action,
                server,
                state.status === 'fulfilled' ? state.value : undefined
            )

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

        const warning = warnings[action]
        let results: PromiseSettledResult<unknown>[] = []
        const confirmed = await confirm(
            targets.length > 0
                ? {
                      title: confirmTitle(action, targets),
                      description:
                          targets.length > 1 ||
                          warning ||
                          skipSentences.length ? (
                              <>
                                  {targets.length > 1 && (
                                      <p className='text-foreground'>
                                          {listServerNames(targets)}
                                      </p>
                                  )}
                                  {warning && <p>{i18n._(warning)}</p>}
                                  {skipSentences}
                              </>
                          ) : undefined,
                      confirmText: i18n._(labels[action]),
                      ...(action === 'kill' && {
                          confirmButton: { variant: 'destructive' },
                      }),
                      action: async () => {
                          results = await settleInTurn(targets, server =>
                              apiFetch(sendPowerCommandRoute(server.uuid), {
                                  body: { command: action },
                              })
                          )
                      },
                      placement: 'center',
                  }
                : {
                      title: i18n._(noneTitles[action]),
                      description: <>{skipSentences}</>,
                      confirmText: i18n._(labels[action]),
                      cancelText: t`Close`,
                      confirmButton: { disabled: true },
                      placement: 'center',
                  }
        )
        setTimeout(() => {
            document.body.style.pointerEvents = 'auto'
        }, 1000)
        if (!confirmed || targets.length === 0) return

        targets.forEach(server =>
            queryClient.invalidateQueries({
                queryKey: serverStateQueries.all(server.uuid),
            })
        )
        refreshListsOncePowered()

        const failed = targets.filter(
            (_, i) => results[i].status === 'rejected'
        )

        if (failed.length) {
            toast.add({
                title: failedTitle(action, failed, targets.length),
                type: 'error',
            })
        } else {
            toast.add({
                title: queuedTitle(action, targets),
                type: 'success',
            })
            onDone?.()
        }
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button variant='outline' loading={pending}>
                    <Trans>Power</Trans>
                    <IconChevronDown className='size-4' />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align='start'>
                {(Object.keys(labels) as PowerAction[]).map(action => (
                    <DropdownMenuItem key={action} onClick={() => run(action)}>
                        {i18n._(labels[action])}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    )
}

export default ServerBulkPowerActions
