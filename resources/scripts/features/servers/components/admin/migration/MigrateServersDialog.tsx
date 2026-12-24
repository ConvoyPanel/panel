import { useNodes } from '@/features/nodes/api.ts'
import { serverQueries } from '@/features/servers/admin/api.ts'
import {
    type MigrationCheck,
    type MigrationNetwork,
    type MigrationPlacement,
    type MigrationStorage,
    queueMigrations,
    useMigrationChecks,
} from '@/features/servers/admin/migration.ts'
import ServerImageMark from '@/features/servers/components/ServerImageMark.tsx'
import { allocatedPercent } from '@/features/servers/components/admin/Create/pickers/NodePicker.tsx'
import { describeMigrationBlock } from '@/features/servers/flag-copy.ts'
import useAfterClose from '@/hooks/use-after-close.ts'
import useAsyncFunction from '@/hooks/use-async-function.ts'
import type { Node } from '@/types/node.ts'
import { type Server, ServerLifecycle } from '@/types/server.ts'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { plural, t } from '@lingui/core/macro'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { useQuery } from '@tanstack/react-query'
import { type ReactElement, useId, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/Card'
import { Checkbox } from '@/components/ui/Checkbox'
import { DiscardGuard } from '@/components/ui/Dialog/dismissal.ts'
import { Field, FieldLabel } from '@/components/ui/Field'
import {
    ResponsiveDialog,
    ResponsiveDialogBody,
    ResponsiveDialogClose,
    ResponsiveDialogContent,
    ResponsiveDialogFooter,
    ResponsiveDialogHeader,
    ResponsiveDialogTitle,
    ResponsiveDialogTrigger,
} from '@/components/ui/ResponsiveDialog'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

import DestinationSelect from './DestinationSelect.tsx'
import MoveFields from './MoveFields.tsx'

const NOWHERE: MigrationPlacement = { storageId: null, networkId: null }

/** Why the node can't be picked for any server, or null when it can. */
const nodeRefusal = (node: Node): string | null => {
    if (!node.isAcceptingServers) return t`Not taking new servers`
    if (node.status === 'unreachable') return t`Not answering`
    if (node.hasQuorum === false) return t`Cut off from most of its cluster`

    return null
}

/** Why the server can't go anywhere, or null when it depends on the node. */
const serverRefusal = (server: Server): string | null => {
    const flag = describeMigrationBlock(server.flagReason)
    if (flag) return flag

    switch (server.lifecycle) {
        case ServerLifecycle.DeferredOsSelection:
        case ServerLifecycle.InstallFailed:
            return t`It has no operating system yet.`
        case ServerLifecycle.Deleting:
            return t`It’s being deleted.`
        case ServerLifecycle.Migrating:
            return t`It’s already moving.`
        default:
            return null
    }
}

type Verdict =
    | { kind: 'waiting' }
    | { kind: 'there' }
    | { kind: 'refused'; reason: string }
    | { kind: 'keeps' | 'changes'; warning: string | null; stranded: number }

const verdictOf = (
    server: Server,
    nodeId: number | null,
    check: MigrationCheck | undefined
): Verdict => {
    if (server.nodeId === nodeId) return { kind: 'there' }

    const refusal = serverRefusal(server)
    if (refusal) return { kind: 'refused', reason: refusal }
    if (!check?.isCurrent) return { kind: 'waiting' }

    const { preview } = check
    if (!preview) {
        return {
            kind: 'refused',
            reason: getApiErrorMessage(
                check.error,
                t`Its node didn’t say whether it can move.`
            ),
        }
    }

    const { candidate, space, storages, storageId } = preview
    const reason =
        candidate.blockedReason ??
        space?.refusal ??
        (preview.isShortOnAddresses
            ? t`The network doesn’t have enough free addresses.`
            : null) ??
        (storages.length > 0 && storageId === null
            ? t`No storage there has the name of its own. Choose one.`
            : null)

    return reason
        ? { kind: 'refused', reason }
        : {
              kind:
                  candidate.disposition === 'reallocate' ? 'changes' : 'keeps',
              warning: space?.warning ?? null,
              stranded: candidate.backupsLeftBehind,
          }
}

/**
 * Each server is checked on its own, so together they can need more than there
 * is. In the order they move, the ones that no longer fit can't.
 */
const verdictsOf = (
    servers: Server[],
    nodeId: number | null,
    checks: Record<string, MigrationCheck>
): Map<string, Verdict> => {
    const bytesOn = new Map<number, number>()
    const addressesFrom = new Map<number, number>()

    return new Map(
        servers.map(server => {
            const verdict = verdictOf(server, nodeId, checks[server.uuid])
            const preview = checks[server.uuid]?.preview

            if (
                !preview ||
                (verdict.kind !== 'keeps' && verdict.kind !== 'changes')
            ) {
                return [server.uuid, verdict]
            }

            const storage = preview.storages.find(
                ({ id }) => id === preview.storageId
            )
            const network = preview.networks.find(
                ({ id }) => id === preview.networkInterfaceId
            )
            const bytes = storage
                ? (bytesOn.get(storage.id) ?? 0) + server.disk
                : 0
            // A network counts its free IPv4 addresses where it has both.
            const ipv4 = preview.allocated.filter(
                ({ version }) => version === 'ipv4'
            ).length
            const addresses = network
                ? (addressesFrom.get(network.id) ?? 0) +
                  (ipv4 || preview.allocated.length)
                : 0

            if (storage?.freeBytes != null && bytes > storage.freeBytes) {
                const name = storage.name

                return [
                    server.uuid,
                    {
                        kind: 'refused',
                        reason: t`${name} doesn’t have room for it after the servers above.`,
                    },
                ]
            }

            if (
                network?.freeAddresses != null &&
                verdict.kind === 'changes' &&
                addresses > network.freeAddresses
            ) {
                const name = network.name

                return [
                    server.uuid,
                    {
                        kind: 'refused',
                        reason: t`${name} has no free address left for it after the servers above.`,
                    },
                ]
            }

            if (storage) bytesOn.set(storage.id, bytes)
            if (network) addressesFrom.set(network.id, addresses)

            return [server.uuid, verdict]
        })
    )
}

/** What any of the servers can go on. Refused only where none can. */
const merged = <T extends MigrationStorage | MigrationNetwork>(
    lists: T[][]
): T[] => {
    const byId = new Map<number, T>()

    lists.flat().forEach(option => {
        const known = byId.get(option.id)
        if (!known || (known.refusal && !option.refusal)) {
            byId.set(option.id, option)
        }
    })

    return [...byId.values()]
}

interface BodyProps {
    /** Undefined while they're read. */
    servers: Server[] | undefined
    onDone: () => void
}

const Body = ({ servers, onDone }: BodyProps) => {
    const [nodeId, setNodeId] = useState<number | null>(null)
    const [placement, setPlacement] = useState(NOWHERE)
    const [acknowledged, setAcknowledged] = useState(false)
    const acknowledgeId = useId()
    const { data: nodes, isPending } = useNodes({ perPage: 100 })

    const listed = servers ?? []
    // Where all of them are already isn't somewhere to move them.
    const homes = new Set(listed.map(server => server.nodeId))
    const destinations = (nodes?.items ?? []).filter(
        node => homes.size !== 1 || !homes.has(node.id)
    )
    const target = destinations.find(({ id }) => id === nodeId)

    const checks = useMigrationChecks(
        listed
            .filter(
                server => server.nodeId !== nodeId && !serverRefusal(server)
            )
            .map(({ uuid }) => uuid),
        nodeId,
        placement
    )
    const verdicts = verdictsOf(listed, nodeId, checks)
    const previews = Object.values(checks).flatMap(({ preview }) =>
        preview ? [preview] : []
    )

    const movable = listed.filter(({ uuid }) => {
        const kind = verdicts.get(uuid)?.kind

        return kind === 'keeps' || kind === 'changes'
    })
    const changing = movable.filter(
        ({ uuid }) => verdicts.get(uuid)?.kind === 'changes'
    ).length
    const isChecking =
        nodeId !== null &&
        listed.some(({ uuid }) => verdicts.get(uuid)?.kind === 'waiting')

    const place = (next: MigrationPlacement) => {
        setPlacement(next)
        setAcknowledged(false)
    }

    const [state, submit] = useAsyncFunction(async () => {
        if (nodeId === null || !target) return

        try {
            await queueMigrations(
                movable.map(({ uuid }) => uuid),
                nodeId,
                placement,
                acknowledged
            )
        } catch (e) {
            toast.add({
                title: t`Couldn’t move the servers`,
                description: getApiErrorMessage(e, t`Try again in a moment.`),
                type: 'error',
            })
            throw e
        }

        const name = isolate(target.displayName)
        toast.add({
            title: plural(movable.length, {
                one: `Moving # server to ${name}`,
                other: `Moving # servers to ${name}`,
            }),
            type: 'success',
        })
        onDone()
        await queryClient.invalidateQueries({ queryKey: serverQueries.all() })
    })

    return (
        <>
            <DiscardGuard isDirty={nodeId !== null} />
            <ResponsiveDialogHeader>
                <ResponsiveDialogTitle>
                    {servers ? (
                        <Plural
                            value={servers.length}
                            one={'Migrate # server'}
                            other={'Migrate # servers'}
                        />
                    ) : (
                        <Trans>Migrate servers</Trans>
                    )}
                </ResponsiveDialogTitle>
            </ResponsiveDialogHeader>
            <ResponsiveDialogBody className={'space-y-4'}>
                {isPending || !servers ? (
                    <Skeleton className={'h-[68px] w-full'} />
                ) : (
                    <DestinationSelect
                        destinations={destinations.map(node => {
                            const percent = allocatedPercent(node)

                            return {
                                key: String(node.id),
                                name: node.displayName,
                                keywords: node.tags,
                                facts: [
                                    node.tags.join(', '),
                                    t`${percent}% allocated`,
                                ]
                                    .filter(Boolean)
                                    .join(' · '),
                                refusal: nodeRefusal(node),
                            }
                        })}
                        value={nodeId === null ? null : String(nodeId)}
                        onPick={key => {
                            setNodeId(Number(key))
                            place(NOWHERE)
                        }}
                    />
                )}

                <MoveFields
                    isForSeveral
                    storages={merged(previews.map(row => row.storages))}
                    storageId={placement.storageId}
                    onStorage={storageId => place({ ...placement, storageId })}
                    networks={merged(previews.map(row => row.networks))}
                    networkId={placement.networkId}
                    onNetwork={networkId => place({ ...placement, networkId })}
                />

                {servers && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                <Trans>Moved one after another</Trans>
                            </CardTitle>
                        </CardHeader>
                        <CardContent variant={'rows'} as={'ul'}>
                            {servers.map(server => (
                                <ServerRow
                                    key={server.uuid}
                                    server={server}
                                    // Nothing to say before a node is picked.
                                    verdict={
                                        nodeId === null
                                            ? null
                                            : verdicts.get(server.uuid)!
                                    }
                                />
                            ))}
                        </CardContent>
                    </Card>
                )}

                {changing > 0 && !isChecking && (
                    <Field orientation={'horizontal'}>
                        <Checkbox
                            id={acknowledgeId}
                            checked={acknowledged}
                            onCheckedChange={next =>
                                setAcknowledged(Boolean(next))
                            }
                        />
                        <FieldLabel htmlFor={acknowledgeId}>
                            <Plural
                                value={changing}
                                one={'Change the addresses of # server'}
                                other={'Change the addresses of # servers'}
                            />
                        </FieldLabel>
                    </Field>
                )}
            </ResponsiveDialogBody>
            <ResponsiveDialogFooter className={'mt-4'}>
                <ResponsiveDialogClose
                    render={
                        <Button variant={'ghost'} type={'button'}>
                            <Trans>Cancel</Trans>
                        </Button>
                    }
                />
                <Button
                    disabled={
                        movable.length === 0 ||
                        isChecking ||
                        (changing > 0 && !acknowledged)
                    }
                    loading={state.loading}
                    onClick={() => submit()}
                >
                    {movable.length === 0 || isChecking
                        ? t`Migrate`
                        : plural(movable.length, {
                              one: 'Migrate # server',
                              other: 'Migrate # servers',
                          })}
                </Button>
            </ResponsiveDialogFooter>
        </>
    )
}

const ServerRow = ({
    server,
    verdict,
}: {
    server: Server
    verdict: Verdict | null
}) => {
    const { t } = useLingui()
    const node = isolate(server.node?.displayName ?? '')
    const stranded = verdict && 'stranded' in verdict ? verdict.stranded : 0
    const details =
        verdict?.kind === 'refused'
            ? [verdict.reason]
            : verdict && 'warning' in verdict
              ? [
                    verdict.warning,
                    stranded > 0 &&
                        plural(stranded, {
                            one: `# backup stays on ${node} and can’t be restored.`,
                            other: `# backups stay on ${node} and can’t be restored.`,
                        }),
                ].filter(Boolean)
              : []

    return (
        <li className={'flex min-h-11 items-center gap-3 px-3 py-2'}>
            <ServerImageMark image={server.image} />
            <span className={'flex min-w-0 flex-1 flex-col'}>
                <span className={'text-foreground truncate font-medium'}>
                    <bdi>{server.name}</bdi>
                </span>
                {details.map(detail => (
                    <span
                        key={String(detail)}
                        className={
                            'text-muted-foreground text-[13px] leading-[18px]'
                        }
                    >
                        {detail}
                    </span>
                ))}
            </span>
            {verdict && (
                <span
                    className={cn(
                        'shrink-0',
                        verdict.kind === 'refused'
                            ? 'text-danger-text'
                            : 'text-muted-foreground'
                    )}
                >
                    {verdict.kind === 'waiting' && (
                        <Skeleton className={'h-4 w-28'} />
                    )}
                    {verdict.kind === 'there' && t`Already there`}
                    {verdict.kind === 'refused' && t`Can’t move`}
                    {verdict.kind === 'keeps' && t`Keeps its addresses`}
                    {verdict.kind === 'changes' && t`Gets new addresses`}
                </span>
            )}
        </li>
    )
}

type Props = {
    /** The button that opens it. */
    trigger: ReactElement
    /** Called once they're on their way and the dialog has closed. */
    onDone?: () => void
} & (
    | { servers: Server[]; nodeId?: undefined }
    /** All the servers on this node. */
    | { servers?: undefined; nodeId: number }
)

/**
 * Moves several servers to one node. It says what that does to each of them
 * and which can't go, and the panel then moves them one after another.
 */
const MigrateServersDialog = ({ trigger, onDone, servers, nodeId }: Props) => {
    const [open, setOpen] = useState(false)
    const [afterClose, onOpenChangeComplete] = useAfterClose()
    const { data: onNode } = useQuery({
        ...serverQueries.onNode(nodeId),
        enabled: open && nodeId !== undefined,
    })

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={setOpen}
            onOpenChangeComplete={onOpenChangeComplete}
        >
            <ResponsiveDialogTrigger render={trigger} />
            <ResponsiveDialogContent>
                <Body
                    servers={servers ?? onNode}
                    onDone={() => {
                        // The selection's bar goes with the selection, and
                        // takes the dialog along.
                        afterClose(() => onDone?.())
                        setOpen(false)
                    }}
                />
            </ResponsiveDialogContent>
        </ResponsiveDialog>
    )
}

export default MigrateServersDialog
