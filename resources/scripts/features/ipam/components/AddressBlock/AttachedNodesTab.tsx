import Can from '@/features/auth/components/Can.tsx'
import PageLink from '@/features/auth/components/PageLink.tsx'
import {
    addressBlockGroupQueries,
    useAddressBlockGroup,
    useAttachedNodes,
} from '@/features/ipam/api.ts'
import AttachNodeModal from '@/features/ipam/components/AddressBlock/AttachNodeModal.tsx'
import DetachNodeModal from '@/features/ipam/components/AddressBlock/DetachNodeModal.tsx'
import usePoolMutator from '@/features/ipam/hooks/use-pool-mutator.ts'
import useDataTable from '@/hooks/use-data-table.ts'
import { Route } from '@/routes/_app/admin/_dashboard/ipam/$addressBlockGroupId.tsx'
import {
    NetworkInterface,
    PaginatedNetworkInterfaces,
} from '@/types/network-interface.ts'
import { Node } from '@/types/node.ts'
import { t } from '@lingui/core/macro'
import { Trans } from '@lingui/react/macro'
import { IconPlus, IconServer } from '@tabler/icons-react'
import { ColumnDef } from '@tanstack/react-table'
import { useState } from 'react'

import { Button } from '@/components/ui/Button'
import { DataTable } from '@/components/ui/DataTable'
import DataTableColumnHeader from '@/components/ui/DataTable/DataTableColumnHeader.tsx'
import { DropdownMenuItem } from '@/components/ui/DropdownMenu'
import { SimpleEmptyState } from '@/components/ui/EmptyStates'
import Actions, { actionsColumn } from '@/components/ui/Table/Actions.tsx'
import LongText from '@/components/ui/Table/LongText.tsx'
import { TabsContent } from '@/components/ui/Tabs'

/** The node's mark and name, as the Nodes list draws them. */
const NodeName = ({ node }: { node: Node | undefined }) => (
    <span className={'flex min-w-0 items-center gap-2.5'}>
        <span
            aria-hidden
            className={
                'bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px]'
            }
        >
            <IconServer className={'size-4'} stroke={1.75} />
        </span>
        {node && (
            <PageLink
                className={
                    'text-foreground truncate font-medium underline-offset-4 hover:underline'
                }
                to='/admin/nodes/$nodeId'
                params={{ nodeId: String(node.id) }}
            >
                {node.displayName}
            </PageLink>
        )}
    </span>
)

/** The VLAN the pool serves on a bridge; nothing for a bridge without VLANs. */
const vlanLabel = ({ isVlanAware, poolVlanTag }: NetworkInterface) =>
    !isVlanAware ? null : poolVlanTag === null ? t`Any` : t`VLAN ${poolVlanTag}`

const AttachedNodesTab = () => {
    const [attaching, setAttaching] = useState(false)
    // The Blocks tab on the same page has `page`, `sort` and `query`.
    const { queryParams, tableProps } = useDataTable({ urlPrefix: 'nodes' })
    const { addressBlockGroupId } = Route.useParams()
    const { data, isPlaceholderData, isError, refetch } = useAttachedNodes(
        Number(addressBlockGroupId),
        queryParams
    )
    const mutate = usePoolMutator<PaginatedNetworkInterfaces>(
        addressBlockGroupQueries.nodes(Number(addressBlockGroupId), queryParams)
            .queryKey
    )

    const [selected, setSelected] = useState<NetworkInterface | null>(null)
    // A NAT network's pool stays on that network alone: no attach or detach.
    const { data: group } = useAddressBlockGroup()
    const isLocked = !!group?.natNetwork

    const attach = isLocked ? undefined : (
        <Can permission='address-block-groups.manage'>
            <Button onClick={() => setAttaching(true)}>
                <IconPlus className={'size-4'} />
                <Trans>Attach node</Trans>
            </Button>
        </Can>
    )

    const renderActions = (networkInterface: NetworkInterface) => (
        <DropdownMenuItem
            variant={'destructive'}
            onClick={() => setSelected(networkInterface)}
        >
            <Trans>Detach</Trans>
        </DropdownMenuItem>
    )

    const columns: ColumnDef<NetworkInterface>[] = [
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Node`} />
            ),
            id: 'node',
            accessorFn: row => row.node?.displayName,
            enableHiding: false,
            meta: { skeletonWidth: '6rem' },
            cell: ({ row }) => <NodeName node={row.original.node} />,
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Address`} />
            ),
            id: 'fqdn',
            accessorFn: row => row.node?.fqdn,
            meta: { skeletonWidth: '8rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <LongText>{row.original.node?.fqdn}</LongText>
                </span>
            ),
        },
        {
            enableSorting: true,
            header: ({ column }) => (
                <DataTableColumnHeader column={column} title={t`Interface`} />
            ),
            accessorKey: 'name',
            meta: { skeletonWidth: '3rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground'}>
                    <LongText>{row.original.name}</LongText>
                </span>
            ),
        },
        {
            header: 'VLAN',
            accessorKey: 'poolVlanTag',
            meta: { skeletonWidth: '3rem' },
            cell: ({ row }) => (
                <span className={'text-muted-foreground tabular-nums'}>
                    {vlanLabel(row.original)}
                </span>
            ),
        },
        ...(isLocked
            ? []
            : [
                  actionsColumn<NetworkInterface>(
                      ({ row }) => renderActions(row.original),
                      { permission: 'address-block-groups.manage' }
                  ),
              ]),
    ]

    return (
        <TabsContent value={'nodes'}>
            <DataTable
                listName='nodes'
                paginated
                searchable
                searchPlaceholder={t`Search nodes`}
                toolbar
                data={data}
                columns={columns}
                isPlaceholderData={isPlaceholderData}
                isError={isError}
                onRetry={refetch}
                mobileRow={row => {
                    const networkInterface = row.original

                    return (
                        <div
                            role={'listitem'}
                            className={'flex items-center gap-3 py-3 pr-2 pl-4'}
                        >
                            <div
                                className={'flex min-w-0 flex-1 flex-col gap-1'}
                            >
                                <NodeName node={networkInterface.node} />
                                <span
                                    className={
                                        'text-hint text-muted-foreground truncate'
                                    }
                                >
                                    {[
                                        networkInterface.node?.fqdn,
                                        networkInterface.name,
                                        vlanLabel(networkInterface),
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </div>
                            {!isLocked && (
                                <Actions
                                    permission={'address-block-groups.manage'}
                                >
                                    {renderActions(networkInterface)}
                                </Actions>
                            )}
                        </div>
                    )
                }}
                rightActions={attach}
                emptyState={
                    <SimpleEmptyState
                        illustration={'node'}
                        title={t`No nodes`}
                        description={t`Attach the nodes whose servers can use this group's addresses.`}
                        action={attach}
                        permission={'address-block-groups.manage'}
                    />
                }
                {...tableProps}
            />
            <AttachNodeModal
                mutate={mutate}
                open={attaching}
                onOpenChange={setAttaching}
            />
            <DetachNodeModal
                mutate={mutate}
                networkInterface={selected}
                open={!!selected}
                onOpenChange={open => !open && setSelected(null)}
            />
        </TabsContent>
    )
}

export default AttachedNodesTab
