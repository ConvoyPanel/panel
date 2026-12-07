import useNetworkInterfacesModalStore from '@/features/nodes/hooks/use-network-interfaces-modal-store.ts'
import useVlansModalStore from '@/features/nodes/hooks/use-vlans-modal-store.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import {
    NetworkInterface,
    NodeBridge,
    Vlan,
} from '@/types/network-interface.ts'
import { cn } from '@/utils'
import { IconCornerDownRight } from '@tabler/icons-react'
import { Fragment } from 'react'

import { Badge, Tag } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card } from '@/components/ui/Card'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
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
 * Columns that give way on a narrow screen, so the name, mode, servers and
 * menu still fit at phone width.
 */
const secondary = 'text-muted-foreground hidden @xl:table-cell'
const tertiary = 'hidden @2xl:table-cell'

/** A count, or a faint "None" when there is nothing to count. */
const Count = ({ value }: { value: number }) =>
    value > 0 ? (
        <span className={'tabular-nums'}>{value}</span>
    ) : (
        <span className={'text-faint'}>None</span>
    )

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
    const openVlanModal = useOpenModal(useVlansModalStore)
    const isDeclared = vlan.id !== null

    return (
        <TableRow>
            <TableCell>
                <span className={'flex items-center gap-2 pl-1'}>
                    <IconCornerDownRight
                        aria-hidden
                        className={'text-placeholder size-4 shrink-0'}
                        stroke={1.75}
                    />
                    <span className={'whitespace-nowrap tabular-nums'}>
                        VLAN {vlan.tag}
                    </span>
                </span>
            </TableCell>
            <TableCell className={cn(secondary, 'max-w-0 truncate')}>
                {vlan.name}
            </TableCell>
            <TableCell>
                <span className={'flex gap-1'}>
                    {networkInterface.vlanTag === vlan.tag && (
                        <Tag>bridge default</Tag>
                    )}
                    {!isDeclared && <Tag>undeclared</Tag>}
                </span>
            </TableCell>
            <TableCell className={tertiary} />
            <TableCell className={'text-right'}>
                <Count value={vlan.serversCount} />
            </TableCell>
            <TableCell className={'text-right'}>
                {isDeclared ? (
                    <Actions>
                        <DropdownMenuItem
                            onClick={() =>
                                openVlanModal('edit', {
                                    networkInterface,
                                    vlan,
                                })
                            }
                        >
                            Edit
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant={'destructive'}
                            onClick={() =>
                                openVlanModal('delete', {
                                    networkInterface,
                                    vlan,
                                })
                            }
                        >
                            Delete
                        </DropdownMenuItem>
                    </Actions>
                ) : (
                    <Button
                        size={'sm'}
                        variant={'ghost'}
                        className={'-mr-2'}
                        onClick={() =>
                            openVlanModal('create', { networkInterface, vlan })
                        }
                    >
                        Declare
                    </Button>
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
                Not listed
            </Badge>
        </TooltipTrigger>
        <TooltipContent className={'max-w-64'}>
            Proxmox doesn’t list this bridge on the node. Unless it’s defined in
            a file /etc/network/interfaces sources, servers on it won’t start.
        </TooltipContent>
    </Tooltip>
)

const InterfaceRow = ({
    networkInterface,
    isMissing,
}: {
    networkInterface: NetworkInterface
    isMissing: boolean
}) => {
    const openModal = useOpenModal(useNetworkInterfacesModalStore)
    const openVlanModal = useOpenModal(useVlansModalStore)

    return (
        <TableRow>
            <TableCell
                className={'text-foreground font-medium whitespace-nowrap'}
            >
                <span className={'flex items-center gap-2'}>
                    {networkInterface.name}
                    {isMissing && <MissingBridge />}
                </span>
            </TableCell>
            <TableCell className={cn(secondary, 'max-w-0 truncate')}>
                {networkInterface.description}
            </TableCell>
            <TableCell>
                {/* A trunk is the exception worth a tag; almost every bridge
                    is untagged, which says itself quietly. */}
                <span className={'flex gap-1'}>
                    {networkInterface.isManagedNat && <Tag>NAT</Tag>}
                    {networkInterface.isVlanAware ? (
                        <Tag>trunk</Tag>
                    ) : (
                        !networkInterface.isManagedNat && (
                            <span className={'text-faint'}>Untagged</span>
                        )
                    )}
                    {networkInterface.portForwardStart !== null && (
                        <Tag>
                            ports {networkInterface.portForwardStart}–
                            {networkInterface.portForwardEnd}
                        </Tag>
                    )}
                </span>
            </TableCell>
            <TableCell className={cn(tertiary, 'text-right')}>
                <Count value={networkInterface.addressPoolsCount} />
            </TableCell>
            <TableCell className={'text-right'}>
                <Count value={networkInterface.serversCount} />
            </TableCell>
            <TableCell className={'text-right'}>
                <Actions>
                    <DropdownMenuItem
                        onClick={() => openModal('edit', networkInterface)}
                    >
                        Edit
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
                            Declare VLAN
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => openModal('delete', networkInterface)}
                    >
                        Delete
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
    interfaces: NetworkInterface[]
    /** The node's own bridges; undefined until (or unless) it answers. */
    bridges?: NodeBridge[]
}) => (
    <Card>
        <Table variant={'tray'}>
            <caption className={'sr-only'}>
                Network interfaces on this node
            </caption>
            <TableHeader>
                <TableRow>
                    <TableHead className={'w-px'}>Name</TableHead>
                    <TableHead className={cn(secondary, 'w-full')}>
                        Description
                    </TableHead>
                    <TableHead className={'w-px'}>Mode</TableHead>
                    <TableHead className={cn(tertiary, 'w-px text-right')}>
                        Address pools
                    </TableHead>
                    <TableHead className={'w-px text-right'}>Servers</TableHead>
                    <TableHead className={'w-px'}>
                        <span className={'sr-only'}>Actions</span>
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody>
                {interfaces.map(networkInterface => (
                    <Fragment key={networkInterface.id}>
                        <InterfaceRow
                            networkInterface={networkInterface}
                            isMissing={
                                bridges !== undefined &&
                                !bridges.some(
                                    bridge =>
                                        bridge.name === networkInterface.name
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

export default NetworkInterfaceTable
