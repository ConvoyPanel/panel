import Can from '@/features/auth/components/Can.tsx'
import PageLink from '@/features/auth/components/PageLink.tsx'
import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import { systemAddressLabel } from '@/features/ipam/addressLabel.ts'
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
    addressStateKind,
} from '@/features/ipam/components/AddressStateLabel.tsx'
import IdentityLine from '@/features/ipam/components/IdentityLine.tsx'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import { useAddressModal } from '@/features/ipam/hooks/use-address-modal.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import { AddressMapUnit } from '@/types/address-map.ts'
import {
    Address,
    AddressStateReason,
    PaginatedAddresses,
} from '@/types/address.ts'
import { DataTableFilterField } from '@/types/data-table.ts'
import { Mutator } from '@/types/query.ts'
import { getApiErrorReason } from '@/utils/http.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { useMutation, useQuery } from '@tanstack/react-query'
import { createLazyFileRoute, useParams } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useMemo, useState } from 'react'

import { queryClient } from '@/lib/query-client.ts'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { PageToolbar } from '@/components/ui/PageToolbar'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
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
    <PageLink
        className={
            'text-foreground min-w-0 truncate underline-offset-4 hover:underline'
        }
        to={'/admin/servers/$serverId'}
        params={{ serverId: String(server.id) }}
    >
        <LongText>{server.name}</LongText>
    </PageLink>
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
    const isOnDemand = block?.capacity.isSparse ?? false
    // Every address in an on-demand block is free until it's used, so its list is what's in use.
    // One that was used before still has a row, which a search or the state filter finds.
    const listParams =
        isOnDemand && !queryParams.filters?.ip && !queryParams.filters?.state
            ? {
                  ...queryParams,
                  filters: {
                      ...queryParams.filters,
                      state: ['assigned', 'reserved'],
                  },
              }
            : queryParams
    const { data, isPlaceholderData, isError, refetch } = useAddresses(
        listParams,
        ['server']
    )
    const patchRows = useQueryMutator<PaginatedAddresses>(
        addressQueries.list(groupId, blockId, listParams, ['server']).queryKey
    )
    // Every change moves the list, the map and the block's counts, so all three refetch.
    const mutate: Mutator<PaginatedAddresses> = async updater => {
        if (updater) await patchRows(updater, false)
        await Promise.all([
            queryClient.invalidateQueries({
                queryKey: addressQueries.all(groupId, blockId),
            }),
            queryClient.invalidateQueries({
                queryKey: addressBlockQueries.detail(groupId, blockId).queryKey,
            }),
        ])
    }
    const canManage = useAdminPermission('address-block-groups.manage')
    const openModal = useOpenModal(useAddressModal)
    const openBlockModal = useOpenModal(useAddressBlockModal)

    // Which part of a large block the map shows. The start of it until someone moves.
    const [mapAt, setMapAt] = useState<string>()
    const mapQuery = useQuery(addressQueries.map(groupId, blockId, mapAt))
    const map = mapQuery.data
    const [view, setView] = useState<AddressBlockView>('map')
    const activeView: AddressBlockView = isOnDemand ? 'map' : view

    // A small block is always drawn whole, so there's nowhere to move to.
    const moveMap = (at: string) => {
        if (map?.window) setMapAt(at)
    }

    const [picked, setPicked] = useState<AddressMapUnit[]>([])
    // Anything picked and on screen reads as the map has it now, not as it was when it was picked.
    const selection = useMemo(() => {
        const current = new Map(map?.units.map(unit => [unit.ip, unit]))

        return picked.map(unit => current.get(unit.ip) ?? unit)
    }, [map, picked])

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

    // Reserving asks for a note first; releasing doesn't.
    const [reserving, setReserving] = useState<Address | null>(null)

    const { mutate: release } = useMutation({
        mutationFn: async (address: Address) => {
            await unreserveAddress(groupId, blockId, address.id)
            await mutate()

            toast.add({ title: t`Address released`, type: 'success' })
        },
        onError: e =>
            toast.add({
                title: t`Couldn't update the reservation`,
                description: getApiErrorReason(e),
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
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Address`} />
            ),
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
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`State`} />
            ),
            accessorKey: 'state',
            size: 200,
            meta: { skeletonWidth: '5rem' },
            cell: ({ row }) => (
                <span className={'flex min-w-0 flex-col'}>
                    <AddressStateLabel
                        kind={addressStateKind(row.original)}
                        className={'text-muted-foreground'}
                    />
                    {block && addressStateKind(row.original) === 'system' && (
                        <span className={'text-hint text-faint'}>
                            {systemAddressLabel(block, row.original.ip)}
                        </span>
                    )}
                    {row.original.note && (
                        <span className={'text-hint text-faint truncate'}>
                            {row.original.note}
                        </span>
                    )}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Server`} />
            ),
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
        actionsColumn<Address>(({ row }) => renderActions(row.original), {
            permission: 'address-block-groups.manage',
            disabledReason: ({ row }) => systemReservedReason(row.original),
        }),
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
                        <Can permission={'address-block-groups.manage'}>
                            <Button
                                variant={'outline'}
                                onClick={() => openBlockModal('edit', block)}
                            >
                                <Trans>Edit block</Trans>
                            </Button>
                        </Can>
                    )
                }
            />
            <AddressBlockCard
                block={block}
                mutate={mutate}
                view={activeView}
                onViewChange={setView}
                map={map}
                isMapError={mapQuery.isError}
                onRetryMap={mapQuery.refetch}
                onMove={moveMap}
                onFound={found => {
                    if (found.window) {
                        const at = found.units[0]?.ip

                        queryClient.setQueryData(
                            addressQueries.map(groupId, blockId, at).queryKey,
                            found
                        )
                        setMapAt(at)
                    }

                    setPicked(
                        (found.match ?? []).filter(
                            unit => unit.state !== 'system'
                        )
                    )
                }}
                selection={selection}
                onSelectionChange={setPicked}
                stateFilter={stateFilter}
                onStateFilterChange={setStateFilter}
            />
            {(isOnDemand || view === 'list') && (
                <DataTable
                    data={data}
                    columns={columns}
                    paginated
                    searchable
                    searchPlaceholder={t`Search addresses`}
                    toolbar
                    filterFields={[stateFilterField()]}
                    enableRowSelection={canManage}
                    bulkActions={(addresses, clear) => (
                        <AddressBulkActions
                            selection={addresses.map(address => ({
                                id: address.id,
                                ip: address.ip,
                                kind: addressStateKind(address),
                            }))}
                            addressBlockGroupId={groupId}
                            addressBlockId={blockId}
                            mutate={mutate}
                            onDone={clear}
                        />
                    )}
                    emptyState={
                        isOnDemand && (
                            <SimpleEmptyState
                                illustration={'network'}
                                title={t`Nothing in use`}
                                description={t`Assigned and reserved addresses are listed here.`}
                            />
                        )
                    }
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
                                        {block &&
                                            addressStateKind(address) ===
                                                'system' && (
                                                <span>
                                                    {systemAddressLabel(
                                                        block,
                                                        address.ip
                                                    )}
                                                </span>
                                            )}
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
                                    permission={'address-block-groups.manage'}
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
                onSaved={mutate}
            />
            <DeleteAddressModal mutate={mutate} />
            {/* The block card's Edit opens this. Delete stays on the pool's list: removing the
                block from the page that is about it would strand the reader on a dead route. */}
            <EditAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={async () => {
                    await mutate()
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
