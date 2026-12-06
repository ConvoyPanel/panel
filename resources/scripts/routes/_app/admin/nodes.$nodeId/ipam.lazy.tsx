import {
    AddressBlockGroupQueryParams,
    useAddressBlockGroups,
} from '@/features/ipam/api.ts'
import AddressCapacityMeter from '@/features/ipam/components/AddressCapacityMeter.tsx'
import BlockGroupName from '@/features/ipam/components/BlockGroupName.tsx'
import useDataTable from '@/hooks/use-data-table.ts'
import { AddressBlockGroup } from '@/types/address-block-group.ts'
import { Link, createLazyFileRoute } from '@tanstack/react-router'
import { ColumnDef } from '@tanstack/react-table'

import { buttonVariants } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import { Heading } from '@/components/ui/Typography'

const columns: ColumnDef<AddressBlockGroup>[] = [
    {
        header: 'Name',
        accessorKey: 'name',
        enableHiding: false,
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => <BlockGroupName group={row.original} />,
    },
    {
        header: 'Description',
        accessorKey: 'description',
        meta: { skeletonWidth: '8rem' },
        cell: ({ row }) => (
            <span className={'text-muted-foreground block max-w-72 truncate'}>
                {row.original.description}
            </span>
        ),
    },
    {
        header: 'Blocks',
        accessorKey: 'addressBlocksCount',
        size: 96,
        meta: { skeletonWidth: '1.5rem' },
        cell: ({ row }) => (
            <span className={'text-muted-foreground tabular-nums'}>
                {row.original.addressBlocksCount}
            </span>
        ),
    },
    {
        header: 'Nodes',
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
        header: 'In use',
        meta: { skeletonWidth: '7rem' },
        cell: ({ row }) => (
            <AddressCapacityMeter capacity={row.original.capacity} />
        ),
    },
]

const NodeIpam = () => {
    const { nodeId } = Route.useParams()
    const { queryParams, tableProps } = useDataTable()
    const scopedQueryParams: AddressBlockGroupQueryParams = {
        ...queryParams,
        filters: {
            ...queryParams.filters,
            node_id: Number(nodeId),
        },
    }
    const { data, isPlaceholderData, isError, refetch } =
        useAddressBlockGroups(scopedQueryParams)

    const isUnfiltered =
        !tableProps.query && tableProps.columnFilters.length === 0

    // No block group reaches this node: the empty state is the page.
    if (data && data.pagination.total === 0 && isUnfiltered) {
        return (
            <SimpleEmptyState
                page
                illustration={'network'}
                title={'No block groups'}
                description={'Attach a block group to this node in IPAM.'}
                action={
                    <Link
                        className={buttonVariants({ variant: 'outline' })}
                        to={'/admin/ipam'}
                    >
                        Open IPAM
                    </Link>
                }
            />
        )
    }

    return (
        <>
            <Heading>IPAM</Heading>
            <DataTable
                paginated
                searchable
                searchPlaceholder={'Search block groups'}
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
                            className={'flex items-center gap-3 px-4 py-3'}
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
                                <AddressCapacityMeter
                                    capacity={group.capacity}
                                />
                            </div>
                        </div>
                    )
                }}
                {...tableProps}
            />
        </>
    )
}

export const Route = createLazyFileRoute('/_app/admin/nodes/$nodeId/ipam')({
    component: NodeIpam,
})
