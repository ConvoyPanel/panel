import {
    addressQueries,
    unreserveAddress,
    useAddresses,
} from '@/features/ipam/blocks/addresses/api.ts'
import {
    addressBlockQueries,
    useAddressBlock,
} from '@/features/ipam/blocks/api.ts'
import AddressBlockCard, {
    AddressBlockView,
    blockFacts,
} from '@/features/ipam/components/AddressBlock/AddressBlockCard.tsx'
import AddressBulkActions from '@/features/ipam/components/AddressBlock/AddressBulkActions.tsx'
import DeleteAddressModal from '@/features/ipam/components/AddressBlock/DeleteAddressModal.tsx'
import EditAddressBlockModal from '@/features/ipam/components/AddressBlock/EditAddressBlockModal.tsx'
import EditAddressModal from '@/features/ipam/components/AddressBlock/EditAddressModal'
import ReserveAddressDialog from '@/features/ipam/components/AddressBlock/ReserveAddressDialog.tsx'
import blockCidr from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import AddressStateLabel, {
    AddressStateKind,
    addressStateKind,
} from '@/features/ipam/components/AddressStateLabel.tsx'
import IdentityLine from '@/features/ipam/components/IdentityLine.tsx'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useAddressModal } from '@/features/ipam/hooks/use-address-modal.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import {
    Address,
    AddressStateReason,
    PaginatedAddresses,
} from '@/types/address.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Link, createLazyFileRoute, useParams } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useMemo, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

/**
 * The four states the filter offers, matching what the API counts and what the row shows. `system`
 * is a reserved row the panel made and nobody can release, so it is its own option rather than
 * something the reader has to notice inside "reserved".
 */
const stateFilterField = (): DataTableFilterField<Address> => ({
    id: 'state',
    label: t`State`,
    options: [
        { label: t`Available`, value: 'available' },
        { label: t`Assigned`, value: 'assigned' },
        { label: t`Reserved`, value: 'reserved' },
        { label: t`System`, value: 'system' },
    ],
})

/**
 * Why a system-reserved row has no menu. Network, broadcast and gateway exist so nothing else can
 * take them; offering actions that the API will refuse reads as a missing feature rather than the
 * rule it is.
 */
const systemReservedReason = (address: Address) => {
    const kind = addressStateKind(address)

    if (kind === 'system') {
        return t`Reserved by Convoy. Network, broadcast and gateway addresses can't be released or reassigned.`
    }

    // The destination binding of a migration still in flight. It frees itself
    // when the task lands, and editing or deleting it under a running task is
    // the one way to strand a guest that was about to get it.
    if (kind === 'migrating') {
        return t`Held for a server that's migrating. It's freed when the migration finishes.`
    }

    return undefined
}

const ServerLink = ({ server }: { server: { id: number; name: string } }) => (
    <Link
        className={
            'text-foreground min-w-0 truncate underline-offset-4 hover:underline'
        }
        to={'/admin/servers/$serverId'}
        params={{ serverId: String(server.id) }}
    >
        <bdi>{server.name}</bdi>
    </Link>
)

const BlockIndex = () => {
    const { data: block } = useAddressBlock()
    const { queryParams, tableProps } = useDataTable({ searchKey: 'ip' })
    const { addressBlockGroupId, addressBlockId } = useParams({
        strict: false,
    }) as {
        addressBlockGroupId: number
        addressBlockId: number
    }
    const groupId = Number(addressBlockGroupId)
    const blockId = Number(addressBlockId)
    const { data, isPlaceholderData, isError, refetch } = useAddresses(
        queryParams,
        ['server']
    )
    const mutate = useQueryMutator<PaginatedAddresses>(
        addressQueries.list(groupId, blockId, queryParams, ['server']).queryKey
    )
    const openModal = useOpenModal(useAddressModal)
    const openBlockModal = useOpenModal(useAddressBlockModal)

    /*
     * The map is a separate request from the table: it is the whole space rather than a page of
     * it, and the server refuses to draw a block that is sparse or too large. Fetched regardless
     * of the current view so the toggle only appears when there is something behind it.
     */
    const { data: map } = useQuery(addressQueries.map(groupId, blockId))
    const [view, setView] = useState<AddressBlockView>('map')
    const [selectedIds, setSelectedIds] = useState<number[]>([])

    // A block that cannot be drawn has no map to fall back to.
    const canDrawMap = !!map && !map.sparse && !map.tooLarge
    const activeView: AddressBlockView = canDrawMap ? view : 'list'

    /*
     * One filter, two renderings. The table owns the state as a react-table column filter (which
     * `useDataTable` already folds into `filter[state]` on the request); the map reads and writes
     * that same entry, so switching views never changes what is being shown.
     */
    const stateFilter =
        (tableProps.columnFilters.find(entry => entry.id === 'state')?.value as
            | string[]
            | undefined) ?? []

    const setStateFilter = (states: string[]) =>
        tableProps.setColumnFilters(previous => [
            ...previous.filter(entry => entry.id !== 'state'),
            ...(states.length ? [{ id: 'state', value: states }] : []),
        ])

    // The map hands back address ids; the actions need to know what each one is.
    const mapSelection = useMemo(
        () =>
            (map?.units ?? [])
                .filter(
                    unit =>
                        unit.addressId !== null &&
                        selectedIds.includes(unit.addressId) &&
                        unit.state !== 'ungenerated'
                )
                .map(unit => ({
                    id: unit.addressId!,
                    kind: unit.state as AddressStateKind,
                })),
        [map, selectedIds]
    )

    // Reserving asks for a note first; releasing doesn't.
    const [reserving, setReserving] = useState<Address | null>(null)

    const replaceRow = async (updated: Address) => {
        await mutate(data => {
            if (!data) return
            return {
                ...data,
                items: data.items.map(item =>
                    item.id === updated.id ? updated : item
                ),
            }
        }, false)

        // The header meter reads the block's own counts, which may have moved.
        await queryClient.invalidateQueries({
            queryKey: addressBlockQueries.detail(groupId, blockId).queryKey,
        })
    }

    const { mutate: release } = useMutation({
        mutationFn: async (address: Address) => {
            await replaceRow(
                await unreserveAddress(groupId, blockId, address.id)
            )

            toast.add({ title: t`Address released`, type: 'success' })
        },
        onError: () =>
            toast.add({
                title: t`Couldn't update the reservation`,
                type: 'error',
            }),
    })

    const renderActions = (address: Address) => {
        const kind = addressStateKind(address)

        return (
            <>
                <DropdownMenuItem onClick={() => openModal('edit', address)}>
                    <Trans>Edit</Trans>
                </DropdownMenuItem>
                {kind === 'available' && (
                    <DropdownMenuItem onClick={() => setReserving(address)}>
                        <Trans>Reserve</Trans>
                    </DropdownMenuItem>
                )}
                {kind === 'reserved' &&
                    address.stateReason === AddressStateReason.Admin && (
                        <DropdownMenuItem onClick={() => setReserving(address)}>
                            {address.note ? t`Edit note` : t`Add note`}
                        </DropdownMenuItem>
                    )}
                {kind === 'reserved' && (
                    <DropdownMenuItem onClick={() => release(address)}>
                        <Trans>Release</Trans>
                    </DropdownMenuItem>
                )}
                {/* The destructive item sits below a rule, the way it does in every other menu in
                    IPAM. It used to follow Reserve with nothing between them. */}
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant={'destructive'}
                    onClick={() => openModal('delete', address)}
                >
                    <Trans>Delete</Trans>
                </DropdownMenuItem>
            </>
        )
    }

    const columns: ColumnDef<Address>[] = [
        {
            header: () => <Trans>Address</Trans>,
            accessorKey: 'ip',
            enableHiding: false,
            meta: { skeletonWidth: '7rem' },
            cell: ({ cell }) => (
                <span className={'text-foreground font-medium tabular-nums'}>
                    {cell.getValue<string>()}
                </span>
            ),
        },
        {
            header: () => <Trans>State</Trans>,
            accessorKey: 'state',
            size: 200,
            meta: { skeletonWidth: '5rem' },
            cell: ({ row }) => (
                <span className={'flex min-w-0 flex-col'}>
                    <AddressStateLabel
                        kind={addressStateKind(row.original)}
                        className={'text-muted-foreground'}
                    />
                    {row.original.note && (
                        <span className={'text-hint text-faint truncate'}>
                            {row.original.note}
                        </span>
                    )}
                </span>
            ),
        },
        {
            header: () => <Trans>Server</Trans>,
            accessorKey: 'server',
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) =>
                row.original.server && (
                    <ServerLink server={row.original.server} />
                ),
        },
        {
            header: () => <Trans>MAC address</Trans>,
            accessorKey: 'macAddress',
            meta: { skeletonWidth: '7rem' },
            cell: ({ cell }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {cell.getValue<string | null>()}
                </span>
            ),
        },
        actionsColumn<Address>(
            ({ row }) => renderActions(row.original),
            ({ row }) => systemReservedReason(row.original)
        ),
    ]

    return (
        <>
            <div className={'flex min-w-0 flex-col gap-1.5'}>
                <Heading className={'break-words tabular-nums'}>
                    {block ? blockCidr(block) : ''}
                </Heading>
                {block && <IdentityLine parts={blockFacts(block)} />}
            </div>
            <PageToolbar
                actions={
                    block && (
                        <Button
                            variant={'outline'}
                            onClick={() => openBlockModal('edit', block)}
                        >
                            <Trans>Edit block</Trans>
                        </Button>
                    )
                }
            />
            <AddressBlockCard
                block={block}
                mutate={mutate}
                view={activeView}
                onViewChange={setView}
                map={map}
                selectedIds={selectedIds}
                onSelectedIdsChange={setSelectedIds}
                stateFilter={stateFilter}
                onStateFilterChange={setStateFilter}
                bulkActions={
                    <AddressBulkActions
                        selection={mapSelection}
                        addressBlockGroupId={groupId}
                        addressBlockId={blockId}
                        mutate={async () => {
                            await mutate()
                            await queryClient.invalidateQueries({
                                queryKey: addressQueries.map(groupId, blockId)
                                    .queryKey,
                            })
                            setSelectedIds([])
                        }}
                    />
                }
            />
            {activeView === 'list' && (
                <DataTable
                    data={data}
                    columns={columns}
                    paginated
                    searchable
                    searchPlaceholder={t`Search addresses`}
                    toolbar
                    filterFields={[stateFilterField()]}
                    enableRowSelection
                    bulkActions={addresses => (
                        <AddressBulkActions
                            selection={addresses.map(address => ({
                                id: address.id,
                                kind: addressStateKind(address),
                            }))}
                            addressBlockGroupId={groupId}
                            addressBlockId={blockId}
                            mutate={mutate}
                        />
                    )}
                    isPlaceholderData={isPlaceholderData}
                    isError={isError}
                    onRetry={refetch}
                    mobileRow={row => {
                        const address = row.original

                        return (
                            <div
                                role={'listitem'}
                                className={
                                    'flex items-center gap-3 py-3 pr-2 pl-4'
                                }
                            >
                                <div
                                    className={
                                        'flex min-w-0 flex-1 flex-col gap-1'
                                    }
                                >
                                    <span
                                        className={
                                            'text-foreground truncate font-medium tabular-nums'
                                        }
                                    >
                                        {address.ip}
                                    </span>
                                    <span
                                        className={
                                            'text-hint text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1'
                                        }
                                    >
                                        <AddressStateLabel
                                            kind={addressStateKind(address)}
                                        />
                                        {address.note && (
                                            <span className={'truncate'}>
                                                {address.note}
                                            </span>
                                        )}
                                        {address.server && (
                                            <ServerLink
                                                server={address.server}
                                            />
                                        )}
                                        {address.macAddress && (
                                            <span className={'tabular-nums'}>
                                                {address.macAddress}
                                            </span>
                                        )}
                                    </span>
                                </div>
                                <Actions
                                    disabledReason={systemReservedReason(
                                        address
                                    )}
                                >
                                    {renderActions(address)}
                                </Actions>
                            </div>
                        )
                    }}
                    {...tableProps}
                />
            )}
            <EditAddressModal mutate={mutate} />
            <ReserveAddressDialog
                addressBlockGroupId={groupId}
                addressBlockId={blockId}
                address={reserving}
                close={() => setReserving(null)}
                onSaved={replaceRow}
            />
            <DeleteAddressModal mutate={mutate} />
            {/* The block card's Edit opens this. Delete stays on the pool's list: removing the
                block from the page that is about it would strand the reader on a dead route. */}
            <EditAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={async () => {
                    await queryClient.invalidateQueries({
                        queryKey: addressBlockQueries.detail(groupId, blockId)
                            .queryKey,
                    })
                }}
            />
        </>
    )
}

export const Route = createLazyFileRoute(
    '/_app/admin/_dashboard/ipam/$addressBlockGroupId/blocks/$addressBlockId/'
)({
    component: BlockIndex,
})
