import Can from '@/features/auth/components/Can.tsx'
import {
    type ServerAddress,
    useMakePrimaryAddress,
    useRemoveServerAddress,
    useServerAddresses,
} from '@/features/servers/addresses/api.ts'
import AddServerAddressesModal from '@/features/servers/addresses/components/AddServerAddressesModal.tsx'
import { useServer } from '@/features/servers/admin/api.ts'
import ServerNotices from '@/features/servers/components/admin/detail/ServerNotices.tsx'
import { versionLabels } from '@/features/servers/networking/address-labels.ts'
import { AddressVersion } from '@/types/address.ts'
import { Trans, useLingui } from '@lingui/react/macro'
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
    const { t } = useLingui()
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
        const { ip } = address
        const version = versionOf(address)
        const nextPrimary = address.isPrimary ? others[0]?.ip : undefined
        const confirmed = await confirm({
            title: t`Remove ${ip}?`,
            description: nextPrimary
                ? t`The server loses this address and ${nextPrimary} becomes its primary ${version} address. The address goes back to its pool.`
                : t`The server loses this address. It goes back to its pool.`,
            confirmText: t`Remove address`,
            confirmButton: { variant: 'destructive' },
            action: () => remove.mutateAsync(address.id),
            actionError: t`Couldn't remove the address`,
        })

        if (confirmed) toast.add({ title: t`Removed ${ip}`, type: 'success' })
    }

    const handleMakePrimary = async (address: ServerAddress) => {
        const { ip } = address
        const version = versionOf(address)

        try {
            await makePrimary.mutateAsync(address.id)
            toast.add({
                title: t`${ip} is now the primary ${version} address`,
                description: t`Takes effect when the server restarts.`,
                type: 'success',
            })
        } catch (e) {
            toast.add({
                title: errorMessage(e, t`Couldn't change the primary address`),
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
                    <Trans>Make primary</Trans>
                </DropdownMenuItem>
            )}
            <DropdownMenuItem
                variant={'destructive'}
                onClick={() => void handleRemove(address)}
            >
                <Trans>Remove</Trans>
            </DropdownMenuItem>
        </>
    )

    const columns: ColumnDef<ServerAddress>[] = [
        {
            header: t`Address`,
            accessorKey: 'ip',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.ip}/{row.original.prefixLength}
                </span>
            ),
        },
        {
            header: t`Version`,
            accessorKey: 'version',
            cell: ({ row }) => versionOf(row.original),
        },
        {
            header: t`Gateway`,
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
                row.original.isPrimary ? (
                    <Badge>
                        <Trans>Primary</Trans>
                    </Badge>
                ) : null,
        },
        {
            id: 'actions',
            size: 40,
            cell: ({ row }) => (
                <Actions permission='servers.manage'>
                    {renderActions(row.original)}
                </Actions>
            ),
        },
    ]

    const addButton = (
        <Can permission='servers.manage'>
            <Button onClick={() => setAddOpen(true)} disabled={!server}>
                <IconPlus className='size-4' />
                <Trans>Add addresses</Trans>
            </Button>
        </Can>
    )

    return (
        <>
            <Heading>
                <Trans>IP addresses</Trans>
            </Heading>
            <ServerNotices serverId={serverId} />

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
                                permission='servers.manage'
                                icon={IconNetworkOff}
                                illustration={'network'}
                                title={t`No IP addresses`}
                                description={t`Add addresses from the pools on this server’s network interface.`}
                                action={addButton}
                            />
                        </CardContent>
                    </Card>
                }
                mobileRow={row => {
                    const address = row.original
                    const { gateway } = address

                    return (
                        <Item variant='muted' size='sm'>
                            <ItemContent className='min-w-0'>
                                <ItemTitle className='font-mono text-xs'>
                                    {address.ip}/{address.prefixLength}
                                </ItemTitle>
                                <ItemDescription>
                                    {versionOf(address)}
                                    {gateway && (
                                        <>
                                            {' · '}
                                            <Trans>gateway {gateway}</Trans>
                                        </>
                                    )}
                                </ItemDescription>
                                {address.isPrimary && (
                                    <Badge className='w-fit'>
                                        <Trans>Primary</Trans>
                                    </Badge>
                                )}
                            </ItemContent>
                            <ItemActions>
                                <Actions permission='servers.manage'>
                                    {renderActions(address)}
                                </Actions>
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
                    vlanTag={server.vlanTag}
                    open={addOpen}
                    onOpenChange={setAddOpen}
                />
            )}
        </>
    )
}

export default ServerAddressesPanel
