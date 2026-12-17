import {
    type ServerAddress,
    useMakePrimaryAddress,
    useRemoveServerAddress,
    useServerAddresses,
} from '@/features/servers/addresses/api.ts'
import AddServerAddressesModal from '@/features/servers/addresses/components/AddServerAddressesModal.tsx'
import { useServer } from '@/features/servers/admin/api.ts'
import { versionLabels } from '@/features/servers/networking/address-labels.ts'
import { AddressVersion } from '@/types/address.ts'
import { IconNetworkOff, IconPlus } from '@tabler/icons-react'
import { ColumnDef } from '@tanstack/react-table'
import { AxiosError } from 'axios'
import { useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import { Badge } from '@/components/ui/Badge'
import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import { DataTable } from '@/components/ui/DataTable'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import {
    Item,
    ItemActions,
    ItemContent,
    ItemDescription,
    ItemTitle,
} from '@/components/ui/Item'
import Actions from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

interface Props {
    serverId: number
}

const errorMessage = (e: unknown, fallback: string): string =>
    e instanceof AxiosError && e.response?.data?.message
        ? e.response.data.message
        : fallback

const versionOf = (address: ServerAddress) =>
    versionLabels[address.version as AddressVersion]

const ServerAddressesPanel = ({ serverId }: Props) => {
    const { data: server } = useServer(serverId)
    const {
        data: addresses,
        isLoading,
        isError,
        refetch,
    } = useServerAddresses(serverId)
    const remove = useRemoveServerAddress(serverId)
    const makePrimary = useMakePrimaryAddress(serverId)
    const confirm = useConfirmationStore(state => state.confirm)
    const [addOpen, setAddOpen] = useState(false)

    const handleRemove = async (address: ServerAddress) => {
        const others = (addresses ?? []).filter(
            other =>
                other.version === address.version && other.id !== address.id
        )
        const confirmed = await confirm({
            title: `Remove ${address.ip}?`,
            description:
                address.isPrimary && others.length > 0
                    ? `The server loses this address and ${others[0].ip} becomes its primary ${versionOf(address)} address. The address goes back to its pool.`
                    : 'The server loses this address. It goes back to its pool.',
        })
        if (!confirmed) return

        try {
            await remove.mutateAsync(address.id)
            toast.add({ title: `Removed ${address.ip}`, type: 'success' })
        } catch (e) {
            toast.add({
                title: errorMessage(e, "Couldn't remove the address"),
                type: 'error',
            })
        }
    }

    const handleMakePrimary = async (address: ServerAddress) => {
        try {
            await makePrimary.mutateAsync(address.id)
            toast.add({
                title: `${address.ip} is now the primary ${versionOf(address)} address`,
                type: 'success',
            })
        } catch (e) {
            toast.add({
                title: errorMessage(e, "Couldn't change the primary address"),
                type: 'error',
            })
        }
    }

    const renderActions = (address: ServerAddress) => (
        <>
            {!address.isPrimary && (
                <DropdownMenuItem
                    onClick={() => void handleMakePrimary(address)}
                >
                    Make primary
                </DropdownMenuItem>
            )}
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => void handleRemove(address)}
            >
                Remove
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<ServerAddress>[] = [
        {
            header: 'Address',
            accessorKey: 'ip',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.ip}/{row.original.prefixLength}
                </span>
            ),
        },
        {
            header: 'Version',
            accessorKey: 'version',
            cell: ({ row }) => versionOf(row.original),
        },
        {
            header: 'Gateway',
            accessorKey: 'gateway',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.gateway ?? '—'}
                </span>
            ),
        },
        {
            header: 'MAC',
            accessorKey: 'macAddress',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.macAddress ?? '—'}
                </span>
            ),
        },
        {
            id: 'primary',
            cell: ({ row }) =>
                row.original.isPrimary ? <Badge>Primary</Badge> : null,
        },
        {
            id: 'actions',
            size: 40,
            cell: ({ row }) => <Actions>{renderActions(row.original)}</Actions>,
        },
    ]

    const addButton = (
        <Button onClick={() => setAddOpen(true)} disabled={!server}>
            <IconPlus className='size-4' />
            Add addresses
        </Button>
    )

    return (
        <>
            <Heading>IP addresses</Heading>
            <p className='text-muted-foreground -mt-2 text-sm'>
                Cloud-init configures the primary IPv4 and IPv6 address on the
                server, and it picks up a new one when it restarts. Other
                addresses are let through its firewall and have to be set up
                inside the server.
            </p>

            <DataTable
                toolbar
                data={addresses}
                columns={columns}
                isPlaceholderData={isLoading}
                isError={isError}
                onRetry={refetch}
                skeletonRows={2}
                rightActions={addButton}
                emptyState={
                    <Card>
                        <CardContent>
                            <SimpleEmptyState
                                icon={IconNetworkOff}
                                illustration={'network'}
                                title='No IP addresses'
                                description='Add addresses from the pools on this server’s network interface.'
                                action={addButton}
                            />
                        </CardContent>
                    </Card>
                }
                mobileRow={row => {
                    const address = row.original

                    return (
                        <Item variant='muted' size='sm'>
                            <ItemContent className='min-w-0'>
                                <ItemTitle className='font-mono text-xs'>
                                    {address.ip}/{address.prefixLength}
                                </ItemTitle>
                                <ItemDescription>
                                    {versionOf(address)}
                                    {address.gateway
                                        ? ` · gateway ${address.gateway}`
                                        : ''}
                                </ItemDescription>
                                {address.isPrimary && (
                                    <Badge className='w-fit'>Primary</Badge>
                                )}
                            </ItemContent>
                            <ItemActions>
                                <Actions>{renderActions(address)}</Actions>
                            </ItemActions>
                        </Item>
                    )
                }}
            />

            {server && (
                <AddServerAddressesModal
                    serverId={serverId}
                    nodeId={server.nodeId}
                    networkInterfaceId={server.networkInterfaceId}
                    open={addOpen}
                    onOpenChange={setAddOpen}
                />
            )}
        </>
    )
}

export default ServerAddressesPanel
