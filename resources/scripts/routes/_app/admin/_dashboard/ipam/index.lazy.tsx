import Can from '@/features/auth/components/Can.tsx'
import {
    addressBlockGroupQueries,
    useAddressBlockGroups,
} from '@/features/ipam/api.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
import AddressCapacityMeter from '@/features/ipam/components/AddressCapacityMeter.tsx'
import BlockGroupName from '@/features/ipam/components/BlockGroupName.tsx'
import CreateBlockGroupModal from '@/features/ipam/components/CreateBlockGroupModal.tsx'
import DeleteBlockGroupModal from '@/features/ipam/components/DeleteBlockGroupModal.tsx'
import EditBlockGroupModal from '@/features/ipam/components/EditBlockGroupModal.tsx'
import IpamSummaryCards from '@/features/ipam/components/IpamSummaryCards.tsx'
import useBlockGroupModalStore from '@/features/ipam/hooks/use-block-group-modal-store.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import useQueryMutator from '@/hooks/use-query-mutator.ts'
import {
    AddressBlockGroup,
    PaginatedAddressBlockGroups,
} from '@/types/address-block-group.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import ListPage from '@/components/ui/ListPage'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'

/** The pool's first networks, and how many more there are. */
const PoolRanges = ({ ranges }: { ranges: string[] }) => (
    <span
        className={'text-muted-foreground whitespace-nowrap tabular-nums'}
        title={ranges.join(', ')}
    >
        {ranges.slice(0, 2).join(', ')}
        {ranges.length > 2 && ` +${ranges.length - 2}`}
    </span>
)

const IpamIndex = () => {
    const [adding, setAdding] = useState(false)
    const { t } = useLingui()
    const { queryParams, tableProps, isUnfiltered } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } =
        useAddressBlockGroups(queryParams)
    const mutate = useQueryMutator<PaginatedAddressBlockGroups>(
        addressBlockGroupQueries.list(queryParams).queryKey
    )
    const openModal = useOpenModal(useBlockGroupModalStore)

    const renderActions = (group: AddressBlockGroup) => (
        <>
            <DropdownMenuItem onClick={() => openModal('edit', group)}>
                <Trans>Edit</Trans>
            </DropdownMenuItem>
            {/* A NAT network's pool goes when the network is deleted. */}
            {!group.natNetwork && (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => openModal('delete', group)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </>
            )}
        </>
    )

    const columns: ColumnDef<AddressBlockGroup>[] = [
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Name`} />
            ),
            accessorKey: 'name',
            enableHiding: false,
            meta: { skeletonWidth: '7rem' },
            cell: ({ row }) => <BlockGroupName group={row.original} />,
        },
        {
            header: () => <Trans>Description</Trans>,
            accessorKey: 'description',
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span
                    className={'text-muted-foreground block max-w-72 truncate'}
                >
                    {row.original.description}
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Blocks`} />
            ),
            accessorKey: 'addressBlocksCount',
            meta: { skeletonWidth: '9rem' },
            cell: ({ row }) => <PoolRanges ranges={row.original.ipRanges} />,
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Nodes`} />
            ),
            accessorKey: 'nodesCount',
            size: 96,
            meta: { skeletonWidth: '1.5rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {row.original.nodesCount}
                </span>
            ),
        },
        {
            id: 'inUse',
            accessorFn: group => addressCapacity(group.capacity).percent,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`In use`} />
            ),
            meta: { skeletonWidth: '7rem' },
            cell: ({ row }) => (
                <AddressCapacityMeter capacity={row.original.capacity} />
            ),
        },
        actionsColumn<AddressBlockGroup>(
            ({ row }) => renderActions(row.original),
            { permission: 'address-block-groups.manage' }
        ),
    ]

    const addButton = (
        <Can permission='address-block-groups.manage'>
            <Button onClick={() => setAdding(true)}>
                <IconPlus className={'size-4'} />
                <Trans>Add pool</Trans>
            </Button>
        </Can>
    )

    return (
        <ListPage
            title={<Trans>IPAM</Trans>}
            count={
                isUnfiltered && !isPlaceholderData
                    ? data?.pagination.total
                    : undefined
            }
            isLoading={!data && !isError}
            empty={{
                illustration: 'network',
                title: t`No pools`,
                description: t`A pool holds the addresses your servers get. Add one, then its blocks.`,
                action: addButton,
                permission: 'address-block-groups.manage',
            }}
            dialogs={
                <>
                    <CreateBlockGroupModal
                        mutate={mutate}
                        open={adding}
                        onOpenChange={setAdding}
                    />
                    <EditBlockGroupModal mutate={mutate} />
                    <DeleteBlockGroupModal mutate={mutate} />
                </>
            }
        >
            <IpamSummaryCards />
            <DataTable
                paginated
                searchable
                searchPlaceholder={t`Search pools or addresses`}
                toolbar
                data={data}
                columns={columns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const group = row.original

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <BlockGroupName group={group} />
                                {group.description && (
                                    <span
                                        className={
                                            'text-hint text-muted-foreground truncate'
                                        }
                                    >
                                        {group.description}
                                    </span>
                                )}
                                {group.ipRanges.length > 0 && (
                                    <span className={'text-hint truncate'}>
                                        <PoolRanges ranges={group.ipRanges} />
                                    </span>
                                )}
                                <AddressCapacityMeter
                                    capacity={group.capacity}
                                />
                            </div>
                            <Actions permission='address-block-groups.manage'>
                                {renderActions(group)}
                            </Actions>
                        </div>
                    )
                }}
                rightActions={addButton}
                {...tableProps}
            />
        </ListPage>
    )
}

export const Route = createLazyFileRoute('/_app/admin/_dashboard/ipam/')({
    component: IpamIndex,
})
