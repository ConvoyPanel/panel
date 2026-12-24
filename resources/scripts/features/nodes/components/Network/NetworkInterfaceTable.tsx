import { formatVlanTags } from '@/features/nodes/components/Network/bridges.ts'
import useNetworkInterfacesModalStore from '@/features/nodes/hooks/use-network-interfaces-modal-store.ts'
import useVlansModalStore from '@/features/nodes/hooks/use-vlans-modal-store.ts'
import {
    networkInterfaceQueries,
    updateNodeAccess,
} from '@/features/nodes/network-interfaces/api.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useListMemory from '@/hooks/use-list-memory.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import {
    NetworkInterface,
    NodeAccess,
    NodeBridge,
    Vlan,
} from '@/types/network-interface.ts'
import { cn } from '@/utils'
import { Plural, Trans, useLingui } from '@lingui/react/macro'
import { IconCornerDownRight } from '@tabler/icons-react'
import { Fragment, ReactNode } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { NoticeDot } from '@/components/ui/Notice'
import Skeleton from '@/components/ui/Skeleton.tsx'
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/Table'
import Actions from '@/components/ui/Table/Actions.tsx'
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/Tooltip'

/*
 * The IP ranges give way on a narrow screen, so the name, servers and menu
 * still fit at phone width. The name takes the room they leave.
 */
const rangesColumn = 'hidden @xl:table-cell w-full max-w-0'
const nameColumn = 'w-full max-w-0 @xl:w-px @xl:max-w-none whitespace-nowrap'

/** Muted text after a name: what kind of bridge it is, or a VLAN's label. */
const Aside = ({
    children,
    className,
}: {
    children: string
    className?: string
}) => (
    <span
        className={cn(
            'text-muted-foreground max-w-48 min-w-0 truncate font-normal',
            className
        )}
    >
        {children}
    </span>
)

/**
 * The first two ranges, and how many more there are. A node's bridge rarely
 * has more than an IPv4 and an IPv6 block, so two cover the usual case.
 */
const IpRanges = ({ ranges }: { ranges: string[] }) => {
    if (ranges.length === 0) {
        return (
            <span className={'text-faint'}>
                <Trans>None</Trans>
            </span>
        )
    }

    const rest = ranges.slice(2)

    return (
        <span className={'flex min-w-0 items-center gap-1.5'}>
            <span className={'text-muted-foreground truncate tabular-nums'}>
                {ranges.slice(0, 2).join(', ')}
            </span>
            {rest.length > 0 && (
                <Tooltip>
                    <TooltipTrigger asChild>
                        <span className={'text-faint shrink-0'} tabIndex={0}>
                            +{rest.length}
                        </span>
                    </TooltipTrigger>
                    <TooltipContent className={'tabular-nums'}>
                        {rest.join(', ')}
                    </TooltipContent>
                </Tooltip>
            )}
        </span>
    )
}

/** A count, or a faint "None" when there is nothing to count. */
const Count = ({ value }: { value: number }) =>
    value > 0 ? (
        <span className={'tabular-nums'}>{value}</span>
    ) : (
        <span className={'text-faint'}>
            <Trans>None</Trans>
        </span>
    )

/**
 * A VLAN the bridge doesn't let through in Proxmox: the bridge stopped being
 * VLAN-aware, or the tag isn't in its allowed list.
 */
const NotAllowed = ({
    networkInterface,
}: {
    networkInterface: NetworkInterface
}) => {
    const { t } = useLingui()
    const { name, isVlanAware, allowedVlanTags } = networkInterface
    const tags = allowedVlanTags && formatVlanTags(allowedVlanTags)

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <Badge variant={'warning'} tabIndex={0}>
                    <Trans>Not allowed</Trans>
                </Badge>
            </TooltipTrigger>
            <TooltipContent className={'max-w-64'}>
                {isVlanAware && tags
                    ? t`${name} only allows VLAN tags ${tags} in Proxmox.`
                    : t`${name} isn’t VLAN-aware in Proxmox.`}
            </TooltipContent>
        </Tooltip>
    )
}

/**
 * One VLAN under its trunk, indented under the bridge's name. A VLAN that a
 * server carries but nobody declared is tagged, and its action is to declare
 * it: until then there is nothing to name or remove.
 */
const VlanRow = ({
    vlan,
    networkInterface,
}: {
    vlan: Vlan
    networkInterface: NetworkInterface
}) => {
    const { t } = useLingui()
    const openVlanModal = useOpenModal(useVlansModalStore)
    const { tag } = vlan
    const isDeclared = vlan.id !== null
    const label = [
        isDeclared ? vlan.name : t`Undeclared`,
        networkInterface.vlanTag === vlan.tag && t`Bridge default`,
    ]
        .filter(Boolean)
        .join(' · ')

    return (
        <TableRow>
            <TableCell className={nameColumn}>
                <span className={'flex min-w-0 items-center gap-2 pl-1'}>
                    <IconCornerDownRight
                        aria-hidden
                        className={'text-placeholder size-4 shrink-0'}
                        stroke={1.75}
                    />
                    <span className={'shrink-0 tabular-nums'}>
                        <Trans>VLAN {tag}</Trans>
                    </span>
                    {/* Too little room for it beside a badge on a phone. */}
                    {label && (
                        <Aside className={'hidden @md:block'}>{label}</Aside>
                    )}
                    {!vlan.isAllowed && (
                        <NotAllowed networkInterface={networkInterface} />
                    )}
                </span>
            </TableCell>
            <TableCell className={rangesColumn} />
            <TableCell className={'text-right'}>
                <Count value={vlan.serversCount} />
            </TableCell>
            <TableCell className={'text-right'}>
                {isDeclared ? (
                    <Actions permission='nodes.manage' name={t`VLAN ${tag}`}>
                        {/* A bridge that isn't VLAN-aware refuses edits to
                            its VLANs; they can only be deleted. */}
                        {networkInterface.isVlanAware && (
                            <>
                                <DropdownMenuItem
                                    onClick={() =>
                                        openVlanModal('edit', {
                                            networkInterface,
                                            vlan,
                                        })
                                    }
                                >
                                    <Trans>Edit</Trans>
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                            </>
                        )}
                        <DropdownMenuItem
                            variant={'destructive'}
                            onClick={() =>
                                openVlanModal('delete', {
                                    networkInterface,
                                    vlan,
                                })
                            }
                        >
                            <Trans>Delete</Trans>
                        </DropdownMenuItem>
                    </Actions>
                ) : (
                    vlan.isAllowed && (
                        <Button
                            size={'sm'}
                            variant={'ghost'}
                            className={'-mr-2'}
                            onClick={() =>
                                openVlanModal('create', {
                                    networkInterface,
                                    vlan,
                                })
                            }
                        >
                            <Trans>Declare</Trans>
                        </Button>
                    )
                )}
            </TableCell>
        </TableRow>
    )
}

/**
 * Shown when the node answered and its bridge list doesn't have this name.
 * Proxmox only lists bridges in `/etc/network/interfaces` itself, so a bridge
 * in a file it sources is real but still shows this.
 */
const MissingBridge = () => (
    <Tooltip>
        <TooltipTrigger asChild>
            <Badge variant={'warning'} tabIndex={0}>
                <Trans>Not listed</Trans>
            </Badge>
        </TooltipTrigger>
        <TooltipContent className={'max-w-64'}>
            <Trans>
                Proxmox doesn’t list this bridge on the node. Unless it’s
                defined in a file /etc/network/interfaces sources, servers on it
                won’t start.
            </Trans>
        </TooltipContent>
    </Tooltip>
)

/**
 * Under the name of a bridge whose servers can reach the node. A blocked one
 * says nothing: that is how it should be.
 */
const NodeAccessLine = ({ access }: { access: NodeAccess }) => {
    const {
        state,
        error,
        tailnetRule,
        waitingServersCount,
        isSeparationIncomplete,
    } = access
    const line = (text: ReactNode, className?: string) => (
        <span
            className={cn(
                'text-hint text-muted-foreground flex items-start gap-1.5 font-normal whitespace-normal @xl:whitespace-nowrap',
                className
            )}
        >
            {state !== 'blocking' && <NoticeDot className={'mt-[6px]'} />}
            <span>{text}</span>
        </span>
    )

    switch (state) {
        case 'none':
        case 'blocked':
            return isSeparationIncomplete
                ? line(<Trans>Servers can still reach each other</Trans>)
                : null
        case 'blocking':
            return line(<Trans>Blocking access to the node…</Trans>)
        case 'failed':
            return line(
                <Trans>Anchor couldn’t apply this: {error}</Trans>,
                // The node's reason, which can be long.
                'max-w-md @xl:min-w-56 @xl:whitespace-normal'
            )
        case 'waiting':
            if (waitingServersCount > 0) {
                return line(
                    <Plural
                        value={waitingServersCount}
                        one={'The block waits for # server'}
                        other={'The block waits for # servers'}
                    />
                )
            }
    }

    return line(
        tailnetRule ? (
            <Trans>Servers can reach this node and its tailnet</Trans>
        ) : isSeparationIncomplete ? (
            <Trans>Servers can reach this node and each other</Trans>
        ) : (
            <Trans>Servers can reach this node</Trans>
        )
    )
}

/** Whether it's blocked, or about to be. */
const isBlocking = ({ state }: NodeAccess) =>
    ['blocking', 'blocked', 'failed', 'waiting'].includes(state)

const InterfaceRow = ({
    networkInterface,
    isMissing,
}: {
    networkInterface: NetworkInterface
    isMissing: boolean
}) => {
    const { t } = useLingui()
    const openModal = useOpenModal(useNetworkInterfacesModalStore)
    const openVlanModal = useOpenModal(useVlansModalStore)
    const confirm = useConfirmationStore(state => state.confirm)
    const mutate = useQueryMutator<NetworkInterface[]>(
        networkInterfaceQueries.all(networkInterface.nodeId)
    )
    const { id, nodeId, name, nodeAccess } = networkInterface

    const allowAccess = () =>
        confirm({
            title: t`Allow access to the node?`,
            description: t`Servers on ${name} can open SSH, the Proxmox login and Anchor on this node again.`,
            confirmText: t`Allow access`,
            cancelText: t`Cancel`,
            action: async () => {
                const updated = await updateNodeAccess(nodeId, id, null)
                await mutate(
                    list =>
                        list?.map(item => (item.id === id ? updated : item)),
                    false
                )
            },
            actionError: t`Couldn’t allow access to the node`,
        })

    // Only the exceptions are named; a plain bridge is most of them.
    const kind = networkInterface.isManagedNat
        ? 'NAT'
        : networkInterface.isVlanAware
          ? t`VLAN-aware`
          : null

    return (
        <TableRow>
            <TableCell
                className={cn(nameColumn, 'text-foreground font-medium')}
            >
                <span className={'flex min-w-0 items-center gap-2'}>
                    <span className={'shrink-0'}>{networkInterface.name}</span>
                    {kind && <Aside>{kind}</Aside>}
                    {isMissing && <MissingBridge />}
                </span>
                {nodeAccess && <NodeAccessLine access={nodeAccess} />}
            </TableCell>
            <TableCell className={rangesColumn}>
                <IpRanges ranges={networkInterface.ipRanges} />
            </TableCell>
            <TableCell className={'text-right'}>
                <Count value={networkInterface.serversCount} />
            </TableCell>
            <TableCell className={'text-right'}>
                <Actions permission='nodes.manage' name={networkInterface.name}>
                    <DropdownMenuItem
                        onClick={() => openModal('edit', networkInterface)}
                    >
                        <Trans>Edit</Trans>
                    </DropdownMenuItem>
                    {networkInterface.isVlanAware && (
                        <DropdownMenuItem
                            onClick={() =>
                                openVlanModal('create', {
                                    networkInterface,
                                    vlan: null,
                                })
                            }
                        >
                            <Trans>Declare VLAN</Trans>
                        </DropdownMenuItem>
                    )}
                    {nodeAccess &&
                        ['open', 'waiting', 'failed'].includes(
                            nodeAccess.state
                        ) && (
                            <DropdownMenuItem
                                onClick={() =>
                                    openModal('block', networkInterface)
                                }
                            >
                                <Trans>Block access to the node</Trans>
                            </DropdownMenuItem>
                        )}
                    {nodeAccess && isBlocking(nodeAccess) && (
                        <DropdownMenuItem onClick={() => void allowAccess()}>
                            <Trans>Allow access to the node</Trans>
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => openModal('delete', networkInterface)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </Actions>
            </TableCell>
        </TableRow>
    )
}

/**
 * A node's bridges as one table, each trunk's VLANs listed under it. A node
 * usually has one or two bridges, so this stays a single tray whether it
 * holds one or fifteen.
 */
const NetworkInterfaceTable = ({
    interfaces,
    bridges,
}: {
    /** Undefined while they load. */
    interfaces: NetworkInterface[] | undefined
    /** The node's own bridges; undefined until (or unless) it answers. */
    bridges?: NodeBridge[]
}) => {
    const placeholders = Math.min(useListMemory() || 1, 20)

    return (
        <Card>
            <Table variant={'tray'}>
                <caption className={'sr-only'}>
                    <Trans>Network interfaces on this node</Trans>
                </caption>
                <TableHeader>
                    <TableRow>
                        <TableHead className={nameColumn}>
                            <Trans>Name</Trans>
                        </TableHead>
                        <TableHead className={rangesColumn}>
                            <Trans>IP ranges</Trans>
                        </TableHead>
                        <TableHead className={'w-px text-right'}>
                            <Trans>Servers</Trans>
                        </TableHead>
                        <TableHead className={'w-px'}>
                            <span className={'sr-only'}>
                                <Trans>Actions</Trans>
                            </span>
                        </TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {!interfaces &&
                        Array.from({ length: placeholders }, (_, index) => (
                            <TableRow key={index}>
                                {[
                                    'w-32',
                                    'w-48',
                                    'ml-auto w-8',
                                    'ml-auto w-5',
                                ].map((width, column) => (
                                    <TableCell
                                        key={column}
                                        className={cn(
                                            column === 1 && rangesColumn
                                        )}
                                    >
                                        <Skeleton
                                            className={cn('h-5', width)}
                                        />
                                    </TableCell>
                                ))}
                            </TableRow>
                        ))}
                    {interfaces?.map(networkInterface => (
                        <Fragment key={networkInterface.id}>
                            <InterfaceRow
                                networkInterface={networkInterface}
                                isMissing={
                                    bridges !== undefined &&
                                    !bridges.some(
                                        bridge =>
                                            bridge.name ===
                                            networkInterface.name
                                    )
                                }
                            />
                            {networkInterface.vlans.map(vlan => (
                                <VlanRow
                                    key={vlan.tag}
                                    vlan={vlan}
                                    networkInterface={networkInterface}
                                />
                            ))}
                        </Fragment>
                    ))}
                </TableBody>
            </Table>
        </Card>
    )
}

export default NetworkInterfaceTable
