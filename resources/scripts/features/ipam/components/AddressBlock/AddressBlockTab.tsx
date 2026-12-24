import Can from '@/features/auth/components/Can.tsx'
import { useAddressBlockGroup } from '@/features/ipam/api.ts'
import {
    addressBlockQueries,
    useAddressBlocks,
} from '@/features/ipam/blocks/api.ts'
import { addressCapacity } from '@/features/ipam/capacity.ts'
import CreateAddressBlockModal from '@/features/ipam/components/AddressBlock/CreateAddressBlockModal.tsx'
import DeleteAddressBlockModal from '@/features/ipam/components/AddressBlock/DeleteAddressBlockModal.tsx'
import EditAddressBlockModal from '@/features/ipam/components/AddressBlock/EditAddressBlockModal.tsx'
import MoveAddressBlockModal from '@/features/ipam/components/AddressBlock/MoveAddressBlockModal.tsx'
import blockCidr, {
    blockLabel,
} from '@/features/ipam/components/AddressBlock/blockCidr.ts'
import AddressCapacityMeter from '@/features/ipam/components/AddressCapacityMeter.tsx'
import { useAddressBlockModal } from '@/features/ipam/hooks/use-address-block-modal.ts'
import usePoolMutator from '@/features/ipam/hooks/use-pool-mutator.ts'
import { useOpenModal } from '@/hooks/create-modal-store.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId/index.lazy.tsx'
import { AddressBlock, PaginatedAddressBlocks } from '@/types/address-block.ts'
import { i18n } from '@lingui/core'
import { plural, t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus } from '@tabler/icons-react'
import { Link } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import {
    DropdownMenuItem,
    DropdownMenuSeparator,
} from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import { TabsContent } from '@/components/ui/Tabs'

/** How many units the block hands out, or that it mints them on demand. */
const units = (block: AddressBlock) => {
    const { total } = addressCapacity(block.capacity)

    return total === null ? t`On demand` : i18n.number(total)
}

const unitsLabel = (block: AddressBlock) => {
    const { total } = addressCapacity(block.capacity)

    return total === null
        ? t`On demand`
        : plural(total, { one: '# unit', other: '# units' })
}

const BlockLink = ({ block }: { block: AddressBlock }) => (
    <Link
        className={
            'text-foreground min-w-0 truncate font-medium tabular-nums underline-offset-4 hover:underline'
        }
        to='/admin/ipam/$addressBlockGroupId/blocks/$addressBlockId'
        params={{
            addressBlockGroupId: String(block.addressBlockGroupId),
            addressBlockId: String(block.id),
        }}
    >
        {blockCidr(block)}
    </Link>
)

const AddressBlockTab = () => {
    const [adding, setAdding] = useState(false)
    const { addressBlockGroupId } = Route.useParams()
    const groupId = parseInt(addressBlockGroupId)
    const { queryParams, tableProps } = useDataTable()
    const { data, isPlaceholderData, isError, refetch } =
        useAddressBlocks(queryParams)
    const mutate = usePoolMutator<PaginatedAddressBlocks>(
        addressBlockQueries.list(groupId, queryParams).queryKey
    )
    const openModal = useOpenModal(useAddressBlockModal)
    // A NAT network's block is its subnet in Proxmox: it can be renamed, but
    // not moved or deleted, and the pool takes no other block.
    const { data: group } = useAddressBlockGroup()
    const isLocked = !!group?.natNetwork

    const create = isLocked ? undefined : (
        <Can permission='address-block-groups.manage'>
            <Button onClick={() => setAdding(true)}>
                <IconPlus className={'size-4'} />
                <Trans>Add block</Trans>
            </Button>
        </Can>
    )

    const renderActions = (block: AddressBlock) => (
        <>
            <DropdownMenuItem onClick={() => openModal('edit', block)}>
                <Trans>Edit</Trans>
            </DropdownMenuItem>
            {!isLocked && (
                <>
                    <DropdownMenuItem onClick={() => openModal('move', block)}>
                        <Trans>Move to pool</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        variant={'destructive'}
                        onClick={() => openModal('delete', block)}
                    >
                        <Trans>Delete</Trans>
                    </DropdownMenuItem>
                </>
            )}
        </>
    )

    const columns: ColumnDef<AddressBlock>[] = [
        {
            accessorKey: 'baseIp',
            enableHiding: false,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Block`} />
            ),
            meta: { skeletonWidth: '7rem' },
            cell: ({ row }) => <BlockLink block={row.original} />,
        },
        {
            accessorKey: 'name',
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Name`} />
            ),
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => (
                <span
                    className={'text-muted-foreground block max-w-64 truncate'}
                >
                    {blockLabel(row.original)}
                </span>
            ),
        },
        {
            id: 'handsOut',
            header: () => <Trans>Hands out</Trans>,
            size: 112,
            meta: { skeletonWidth: '2rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    /{row.original.prefixLengthTo}
                </span>
            ),
        },
        {
            id: 'units',
            // TanStack only sorts a column with an accessor. The order itself
            // comes from the server.
            accessorFn: block => addressCapacity(block.capacity).total,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Units`} />
            ),
            size: 112,
            meta: { skeletonWidth: '2rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {units(row.original)}
                </span>
            ),
        },
        {
            id: 'inUse',
            accessorFn: block => addressCapacity(block.capacity).percent,
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`In use`} />
            ),
            meta: { skeletonWidth: '7rem' },
            cell: ({ row }) => (
                <AddressCapacityMeter capacity={row.original.capacity} />
            ),
        },
        actionsColumn<AddressBlock>(({ row }) => renderActions(row.original), {
            permission: 'address-block-groups.manage',
        }),
    ]

    return (
        <TabsContent value={'blocks'}>
            <DataTable
                listName='blocks'
                data={data}
                columns={columns}
                paginated
                searchable
                searchPlaceholder={t`Search blocks`}
                toolbar
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const block = row.original
                    const { prefixLengthTo } = block

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <BlockLink block={block} />
                                <span
                                    className={
                                        'text-hint text-muted-foreground truncate tabular-nums'
                                    }
                                >
                                    {[
                                        blockLabel(block),
                                        t`Hands out /${prefixLengthTo}`,
                                        unitsLabel(block),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                                <AddressCapacityMeter
                                    capacity={block.capacity}
                                />
                            </div>
                            <Actions permission={'address-block-groups.manage'}>
                                {renderActions(block)}
                            </Actions>
                        </div>
                    )
                }}
                rightActions={create}
                emptyState={
                    <SimpleEmptyState
                        illustration={'network'}
                        title={t`No blocks`}
                        description={t`Servers get their addresses from this group's blocks.`}
                        action={create}
                        permission={'address-block-groups.manage'}
                    />
                }
                {...tableProps}
            />
            <CreateAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={mutate}
                open={adding}
                onOpenChange={setAdding}
            />
            <EditAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={mutate}
            />
            <MoveAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={mutate}
            />
            <DeleteAddressBlockModal
                addressBlockGroupId={groupId}
                mutate={mutate}
            />
        </TabsContent>
    )
}

export default AddressBlockTab
