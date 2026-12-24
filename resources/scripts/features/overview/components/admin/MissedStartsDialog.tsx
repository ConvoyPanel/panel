import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { overviewQueries } from '@/features/overview/api.ts'
import {
    type ServerStateData,
    serverStateQueries,
} from '@/features/servers/state/api.ts'
import { settleInTurn } from '@/utils/batches.ts'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import ServerController from '@/wayfinder/actions/App/Http/Controllers/Admin/ServerController'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useQueries, useQueryClient } from '@tanstack/react-query'
import { useState } from 'react'

import { apiFetch } from '@/lib/api.ts'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
} from '@/components/ui/ResponsiveDialog'

import MissedStartRow from './MissedStartRow'

type NodeMissedStarts = App.Data.Admin.Overview.NodeMissedStartsData
type MissedStart = App.Data.Admin.Overview.MissedStartData

const sendPowerCommandRoute =
    ServerController.sendPowerCommand['/api/admin/servers/{server}/power']

/** Reading a server's state asks its node, so many at once are asked less often. */
const FEW = 10

/** Whether it was told to start, and neither runs nor failed to. */
const isPending = (state: ServerStateData | undefined) =>
    !state || (state.powerState !== 'running' && !!state.pendingPowerAction)

const failureOf = (state: ServerStateData | undefined) =>
    state?.powerState === 'stopped' &&
    state.lastPowerAction?.command === 'start' &&
    !state.lastPowerAction.ok
        ? state.lastPowerAction.exitStatus
        : null

/**
 * Its own component, so that each opening starts from the servers that are off
 * then. They stay in the list while the dialog is open, also once they run.
 */
const MissedStarts = ({ servers }: { servers: MissedStart[] }) => {
    const queryClient = useQueryClient()
    const canStart = useAdminPermission('servers.power')
    const [listed] = useState(servers)
    const [sending, setSending] = useState<string[]>([])
    const [sent, setSent] = useState<string[]>([])
    const [refusals, setRefusals] = useState<Record<string, string>>({})

    const states = useQueries({
        queries: listed.map(({ uuid }) => ({
            ...serverStateQueries.detail(uuid),
            enabled: sent.includes(uuid),
            refetchInterval: ({
                state,
            }: {
                state: { data?: ServerStateData }
            }) =>
                isPending(state.data)
                    ? sent.length > FEW
                        ? 10_000
                        : 2_000
                    : false,
        })),
    })

    const start = async (targets: MissedStart[]) => {
        const uuids = targets.map(({ uuid }) => uuid)

        setSending(current => [...current, ...uuids])
        setRefusals(current =>
            Object.fromEntries(
                Object.entries(current).filter(
                    ([uuid]) => !uuids.includes(uuid)
                )
            )
        )

        await settleInTurn(uuids, async uuid => {
            try {
                await apiFetch(sendPowerCommandRoute(uuid), {
                    body: { command: 'start' },
                })
                await queryClient.resetQueries({
                    queryKey: serverStateQueries.all(uuid),
                })
                setSent(current => [...new Set([...current, uuid])])
            } catch (error) {
                setRefusals(current => ({
                    ...current,
                    [uuid]:
                        getApiErrorReason(error) ??
                        t`Couldn't start the server`,
                }))
            } finally {
                setSending(current => current.filter(item => item !== uuid))
            }
        })
    }

    const rows = listed.map((server, i) => {
        const wasSent = sent.includes(server.uuid)
        const state = wasSent ? states[i].data : undefined

        return {
            server,
            state,
            isStarting:
                sending.includes(server.uuid) ||
                (wasSent && !states[i].isError && isPending(state)),
            failure: refusals[server.uuid] ?? failureOf(state),
        }
    })
    const off = rows.filter(
        ({ state, isStarting }) =>
            !isStarting && state?.powerState !== 'running'
    )

    return (
        <>
            <ResponsiveDialogBody>
                <Card>
                    <CardContent variant={'rows'} as={'ul'}>
                        {rows.map(row => (
                            <MissedStartRow
                                key={row.server.uuid}
                                {...row}
                                onStart={
                                    canStart
                                        ? () => void start([row.server])
                                        : undefined
                                }
                            />
                        ))}
                    </CardContent>
                </Card>
            </ResponsiveDialogBody>
            <ResponsiveDialogFooter className={'mt-4'}>
                <ResponsiveDialogClose
                    render={
                        <Button variant={'ghost'} type={'button'}>
                            <Trans>Close</Trans>
                        </Button>
                    }
                />
                {canStart && listed.length > 1 && (
                    <Button
                        disabled={off.length === 0}
                        onClick={() =>
                            void start(off.map(({ server }) => server))
                        }
                    >
                        <Trans>Start all</Trans>
                    </Button>
                )}
            </ResponsiveDialogFooter>
        </>
    )
}

interface Props {
    /** Kept while the dialog closes, also when nothing on the node is off anymore. */
    group: NodeMissedStarts | null
    open: boolean
    onOpenChange: (open: boolean) => void
}

/** The servers that ran before their node restarted and are off now. */
const MissedStartsDialog = ({ group, open, onOpenChange }: Props) => {
    const queryClient = useQueryClient()
    const node = isolate(group?.nodeName ?? '')

    const change = (isOpen: boolean) => {
        onOpenChange(isOpen)
        // The notice behind it counts the ones that are still off.
        if (!isOpen) {
            void queryClient.invalidateQueries({
                queryKey: overviewQueries.all(),
            })
        }
    }

    return (
        <ResponsiveDialog open={open} onOpenChange={change}>
            <ResponsiveDialogContent>
                <ResponsiveDialogHeader>
                    <ResponsiveDialogTitle>
                        <Trans>Off since {node} restarted</Trans>
                    </ResponsiveDialogTitle>
                </ResponsiveDialogHeader>
                {group && <MissedStarts servers={group.servers} />}
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default MissedStartsDialog
