import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    type ComparedGuest,
    type ComparedServer,
    nodeChangeQueries,
    useNodeChangePause,
    useNodeComparison,
} from '@/features/node-changes/api.ts'
import {
    useDeleteServer,
    useUnsuspendServer,
} from '@/features/servers/admin/api.ts'
import { nameGuestLocations } from '@/features/servers/flag-copy.ts'
import ImportGuestLink from '@/features/servers/import/components/ImportGuestLink.tsx'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { listSeparator } from '@/utils/list.ts'
import type { MessageDescriptor } from '@lingui/core'
import { msg, plural } from '@lingui/core/macro'
import { Trans, useLingui } from '@lingui/react/macro'
import { Link, Navigate, createLazyFileRoute } from '@tanstack/react-router'

import { queryClient } from '@/lib/query-client.ts'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import { CardTable, type CardTableColumn } from '@/components/ui/CardTable'
import { CollectionErrorState } from '@/components/ui/EmptyStates'
import { NoticeLine } from '@/components/ui/Notice'
import { StatusDot } from '@/components/ui/Status'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const refresh = () =>
    queryClient.invalidateQueries({ queryKey: nodeChangeQueries.all() })

// The same widths in every table, so the columns line up down the page.
const NAME = 'w-[30%]'
const SECOND = 'w-[21%]'
const ACTION = 'w-[18%]'
const muted = 'text-muted-foreground whitespace-nowrap'

/** What is known about the VM of a server that isn't at the server's node and VMID. */
const whereItsVmMayBe = ({ guestLocations, isReplaced }: ComparedServer) => {
    if (guestLocations.length > 0) {
        const vms = nameGuestLocations(guestLocations)

        return plural(guestLocations.length, {
            one: `${vms} has its UUID`,
            other: `${vms} have its UUID`,
        })
    }

    return isReplaced && <Trans>Another VM has its VMID</Trans>
}

const nameColumn: CardTableColumn<ComparedServer> = {
    key: 'name',
    headerClassName: NAME,
    className: NAME,
    cell: server => {
        const detail = whereItsVmMayBe(server)

        return (
            <span className={'flex min-w-0 flex-col items-start'}>
                <Link
                    to={'/admin/servers/$serverId'}
                    params={{ serverId: String(server.id) }}
                    className={'font-medium hover:underline'}
                >
                    <bdi>{server.name}</bdi>
                </Link>
                {detail && (
                    <span
                        className={
                            'text-hint text-muted-foreground font-normal'
                        }
                    >
                        {detail}
                    </span>
                )}
            </span>
        )
    },
}

const placeColumns = <
    T extends { nodeName: string; vmid: number },
>(): CardTableColumn<T>[] => [
    {
        key: 'node',
        header: <Trans>Node</Trans>,
        headerClassName: 'w-[20%]',
        className: `w-[20%] ${muted}`,
        cell: row => row.nodeName,
    },
    {
        key: 'vmid',
        header: 'VMID',
        headerClassName: 'w-[10%]',
        className: `w-[10%] tabular-nums ${muted}`,
        phone: 'labeled',
        cell: row => row.vmid,
    },
]

const Empty = ({ children }: { children: string }) => (
    <p className={'text-muted-foreground px-4 py-3.5 text-sm'}>{children}</p>
)

/** Servers in Convoy whose VM is gone, or belongs to someone else now. */
const MissingTable = ({
    servers,
    empty,
}: {
    servers: ComparedServer[] | undefined
    empty: string
}) => {
    const { t } = useLingui()
    const canManage = useAdminPermission('servers.manage')
    const confirm = useConfirmationStore(store => store.confirm)
    const remove = useDeleteServer()

    const askToDelete = async (server: ComparedServer) => {
        const name = isolate(server.name)
        const node = isolate(server.nodeName)
        const { vmid } = server

        const confirmed = await confirm({
            title: t`Delete ${name}?`,
            description: server.isReplaced
                ? t`VM ${vmid} on ${node} is another VM now, and is left alone. The server is removed from Convoy. Its backups stay on their storage, but Convoy no longer lists them.`
                : t`Its VM isn't on ${node} anymore. The server is removed from Convoy. Its backups stay on their storage, but Convoy no longer lists them.`,
            confirmText: t`Delete`,
            confirmButton: { variant: 'destructive' },
            action: () =>
                remove.mutateAsync({ uuid: server.uuid, noPurge: true }),
            actionError: t`Couldn't delete the server`,
        })
        if (!confirmed) return

        toast.add({ title: t`Removed ${name} from Convoy`, type: 'success' })
        await refresh()
    }

    return (
        <Card>
            <CardTable
                title={t`Missing on the node`}
                caption={t`Servers in Convoy whose VM is gone`}
                rows={servers}
                rowKey={server => server.uuid}
                empty={<Empty>{empty}</Empty>}
                stackOnPhone
                columns={[
                    nameColumn,
                    {
                        key: 'owner',
                        header: <Trans>Owner</Trans>,
                        headerClassName: SECOND,
                        className: `${SECOND} ${muted}`,
                        cell: server => <bdi>{server.ownerName}</bdi>,
                    },
                    ...placeColumns<ComparedServer>(),
                    {
                        key: 'action',
                        align: 'right',
                        headerClassName: ACTION,
                        className: ACTION,
                        cell: server =>
                            canManage && (
                                <span className={'inline-flex gap-2'}>
                                    {server.guestLocations.length > 0 && (
                                        <ImportGuestLink
                                            guests={server.guestLocations}
                                        />
                                    )}
                                    <Button
                                        size={'sm'}
                                        variant={'destructiveOutline'}
                                        onClick={() => void askToDelete(server)}
                                    >
                                        <Trans>Delete</Trans>
                                    </Button>
                                </span>
                            ),
                    },
                ]}
            />
        </Card>
    )
}

/** VMs on the nodes that Convoy has no server for. */
const UnmanagedTable = ({
    guests,
    empty,
}: {
    guests: ComparedGuest[] | undefined
    empty: string
}) => {
    const { t } = useLingui()
    const canManage = useAdminPermission('servers.manage')

    return (
        <Card>
            <CardTable
                title={t`Not in Convoy`}
                caption={t`VMs on the nodes that Convoy has no server for`}
                rows={guests}
                rowKey={guest => `${guest.nodeId}:${guest.vmid}`}
                empty={<Empty>{empty}</Empty>}
                stackOnPhone
                columns={[
                    {
                        key: 'name',
                        headerClassName: NAME,
                        className: NAME,
                        cell: guest => (
                            <bdi className={'font-medium'}>
                                {guest.name ?? `VM ${guest.vmid}`}
                            </bdi>
                        ),
                    },
                    {
                        key: 'status',
                        header: <Trans>Status</Trans>,
                        headerClassName: SECOND,
                        className: `${SECOND} ${muted}`,
                        cell: guest =>
                            guest.state && (
                                <StatusDot
                                    tone={
                                        guest.state === 'running'
                                            ? 'success'
                                            : 'neutral'
                                    }
                                >
                                    {guest.state === 'running'
                                        ? t`Running`
                                        : t`Stopped`}
                                </StatusDot>
                            ),
                    },
                    ...placeColumns<ComparedGuest>(),
                    {
                        key: 'action',
                        align: 'right',
                        headerClassName: ACTION,
                        className: ACTION,
                        cell: guest =>
                            canManage && <ImportGuestLink guests={[guest]} />,
                    },
                ]}
            />
        </Card>
    )
}

const whatHappens: Record<App.Enums.Node.NodeChangeKind, MessageDescriptor> = {
    stop: msg`Stopped, because it's suspended`,
    undo_migration: msg`Its migration is undone`,
    finish_migration: msg`Its migration is finished`,
    finish_restore: msg`Its restore is finished`,
}

/** What the panel would do to servers by itself after Continue. */
const ChangingTable = ({ servers }: { servers: ComparedServer[] }) => {
    const { t, i18n } = useLingui()
    const canManage = useAdminPermission('servers.manage')
    const suspension = useUnsuspendServer()

    if (servers.length === 0) return null

    const unsuspend = (server: ComparedServer) => {
        const name = isolate(server.name)

        suspension.mutate(server.uuid, {
            onSuccess: () => {
                toast.add({ title: t`Unsuspended ${name}`, type: 'success' })
                void refresh()
            },
            onError: e =>
                toast.add({
                    title: getApiErrorMessage(
                        e,
                        t`Couldn't unsuspend the server`
                    ),
                    type: 'error',
                }),
        })
    }

    return (
        <Card>
            <CardTable
                title={t`Changes when you continue`}
                caption={t`Servers that Convoy changes when you continue`}
                rows={servers}
                rowKey={server => `${server.uuid}:${server.change}`}
                stackOnPhone
                columns={[
                    nameColumn,
                    {
                        key: 'change',
                        header: <Trans>What happens</Trans>,
                        headerClassName: SECOND,
                        className: `${SECOND} text-muted-foreground`,
                        cell: server =>
                            server.change && i18n._(whatHappens[server.change]),
                    },
                    ...placeColumns<ComparedServer>(),
                    {
                        key: 'action',
                        align: 'right',
                        headerClassName: ACTION,
                        className: ACTION,
                        cell: server =>
                            canManage &&
                            (server.guestLocations.length > 0 ? (
                                <ImportGuestLink
                                    guests={server.guestLocations}
                                />
                            ) : (
                                server.change === 'stop' && (
                                    <Button
                                        size={'sm'}
                                        variant={'outline'}
                                        loading={
                                            suspension.isPending &&
                                            suspension.variables === server.uuid
                                        }
                                        onClick={() => unsuspend(server)}
                                    >
                                        <Trans>Unsuspend</Trans>
                                    </Button>
                                )
                            )),
                    },
                ]}
            />
        </Card>
    )
}

/** What differs between a restored panel and its nodes. */
const CompareServersPage = () => {
    const { t } = useLingui()
    const { data: pause } = useNodeChangePause()
    const { data: comparison, error, refetch } = useNodeComparison()

    // Continue was pressed, here or by somebody else.
    if (pause && !pause.isPaused) {
        return <Navigate to={'/admin/servers'} replace />
    }

    const unchecked = comparison?.uncheckedNodes ?? []
    const namesOf = (isUnreachable: boolean) =>
        unchecked
            .filter(node => node.isUnreachable === isUnreachable)
            .map(node => isolate(node.displayName))
            .join(listSeparator())
    const checking = namesOf(false)
    const unreachable = namesOf(true)
    const isComplete = unchecked.length === 0

    return (
        <>
            <Heading>
                <Trans>Compare servers</Trans>
            </Heading>
            {unreachable && (
                <NoticeLine>
                    <Trans>Not answering, so not compared: {unreachable}</Trans>
                </NoticeLine>
            )}
            {checking && (
                <p className={'text-muted-foreground text-sm'} role={'status'}>
                    <Trans>Still comparing: {checking}</Trans>
                </p>
            )}
            {error && !comparison ? (
                <CollectionErrorState
                    error={error}
                    onRetry={() => void refetch()}
                />
            ) : (
                <>
                    <MissingTable
                        servers={comparison?.missing}
                        empty={
                            isComplete
                                ? t`Every server has its VM.`
                                : t`Nothing found so far.`
                        }
                    />
                    <UnmanagedTable
                        guests={comparison?.unmanaged}
                        empty={
                            isComplete
                                ? t`Every VM has a server.`
                                : t`Nothing found so far.`
                        }
                    />
                    <ChangingTable servers={comparison?.changing ?? []} />
                </>
            )}
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/servers/compare'
)({
    component: CompareServersPage,
})
