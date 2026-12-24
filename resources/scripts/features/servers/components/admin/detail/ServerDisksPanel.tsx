import Can from '@/features/auth/components/Can.tsx'
import { useServer } from '@/features/servers/admin/api.ts'
import AddServerDiskModal from '@/features/servers/components/admin/detail/AddServerDiskModal.tsx'
import MoveServerDiskModal from '@/features/servers/components/admin/detail/MoveServerDiskModal.tsx'
import ResizeServerDiskModal from '@/features/servers/components/admin/detail/ResizeServerDiskModal.tsx'
import ServerNotices from '@/features/servers/components/admin/detail/ServerNotices.tsx'
import {
    type ServerDisk,
    useRemoveServerDisk,
    useServerDisks,
} from '@/features/servers/disks/api.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDatabaseOff, IconPlus } from '@tabler/icons-react'
import { ColumnDef } from '@tanstack/react-table'
import byteSize from 'byte-size'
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

const formatBytes = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 2 })

    return `${size.value} ${size.unit}`
}

const ServerDisksPanel = ({ serverId }: Props) => {
    const { t } = useLingui()
    const { data: server } = useServer(serverId)
    const {
        data: disks,
        isLoading,
        isError,
        refetch,
    } = useServerDisks(serverId)
    const remove = useRemoveServerDisk(serverId)
    const confirm = useConfirmationStore(state => state.confirm)

    const [addOpen, setAddOpen] = useState(false)
    const [resizeDisk, setResizeDisk] = useState<ServerDisk | null>(null)
    const [moveDisk, setMoveDisk] = useState<ServerDisk | null>(null)

    const handleRemove = async (disk: ServerDisk) => {
        const name = disk.interface
        const confirmed = await confirm({
            title: t`Remove disk`,
            description: name
                ? t`This detaches ${name} and permanently destroys its data on Proxmox. This cannot be undone.`
                : t`This detaches the disk and permanently destroys its data on Proxmox. This cannot be undone.`,
            confirmText: t`Remove disk`,
            confirmButton: { variant: 'destructive' },
            action: () => remove.mutateAsync(disk.id),
            actionError: t`Couldn't remove the disk`,
        })

        if (confirmed) toast.add({ title: t`Disk removed`, type: 'success' })
    }

    // The primary disk is resized on Build & limits and can't be removed, but
    // it can move like any other.
    const renderActions = (disk: ServerDisk) => (
        <>
            <DropdownMenuItem
                disabled={!!disk.movingToStorageName}
                onClick={() => setMoveDisk(disk)}
            >
                <Trans>Move</Trans>
            </DropdownMenuItem>
            {!disk.isPrimary && (
                <>
                    <DropdownMenuItem
                        disabled={!!disk.movingToStorageName}
                        onClick={() => setResizeDisk(disk)}
                    >
                        <Trans>Resize</Trans>
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant={'destructive'}
                        disabled={!!disk.movingToStorageName}
                        onClick={() => void handleRemove(disk)}
                    >
                        <Trans>Remove</Trans>
                    </DropdownMenuItem>
                </>
            )}
        </>
    )

    const columns: ColumnDef<ServerDisk>[] = [
        {
            header: () => <Trans>Interface</Trans>,
            accessorKey: 'interface',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.interface ?? (
                        <span className='text-muted-foreground'>
                            <Trans>pending</Trans>
                        </span>
                    )}
                </span>
            ),
        },
        {
            header: () => <Trans>Type</Trans>,
            accessorKey: 'isPrimary',
            cell: ({ row }) => (
                <Badge variant={row.original.isPrimary ? 'default' : 'outline'}>
                    {row.original.isPrimary ? t`Primary` : t`Data`}
                </Badge>
            ),
        },
        {
            header: () => <Trans>Storage</Trans>,
            accessorKey: 'storageName',
            cell: ({ row }) => {
                const target = row.original.movingToStorageName

                return (
                    <span className={'flex flex-col'}>
                        <span>{row.original.storageName ?? '—'}</span>
                        {target && (
                            <span className={'text-hint text-muted-foreground'}>
                                <Trans>
                                    Moving to <bdi>{target}</bdi>
                                </Trans>
                            </span>
                        )}
                    </span>
                )
            },
        },
        {
            header: () => <Trans>Size</Trans>,
            accessorKey: 'size',
            cell: ({ row }) => formatBytes(row.original.size),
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
                <Trans>Add disk</Trans>
            </Button>
        </Can>
    )

    return (
        <>
            <Heading>
                <Trans>Disks</Trans>
            </Heading>
            <ServerNotices serverId={serverId} />

            <DataTable
                toolbar
                data={disks}
                columns={columns}
                isPlaceholderData={isLoading}
                isError={isError}
                onRetry={refetch}
                skeletonRows={3}
                rightActions={addButton}
                emptyState={
                    <Card>
                        <CardContent>
                            <SimpleEmptyState
                                permission='servers.manage'
                                icon={IconDatabaseOff}
                                illustration={'storage'}
                                title={t`No attached disks`}
                                description={t`Add a disk to expand this server’s storage.`}
                                action={addButton}
                            />
                        </CardContent>
                    </Card>
                }
                mobileRow={row => {
                    const disk = row.original
                    const target = disk.movingToStorageName

                    return (
                        <Item variant='muted' size='sm'>
                            <ItemContent className='min-w-0'>
                                <ItemTitle className='font-mono text-xs'>
                                    {disk.interface ?? t`Pending`}
                                </ItemTitle>
                                <ItemDescription>
                                    {disk.storageName ?? t`Unknown storage`} ·{' '}
                                    {formatBytes(disk.size)}
                                    {target && (
                                        <>
                                            {' · '}
                                            <Trans>
                                                Moving to <bdi>{target}</bdi>
                                            </Trans>
                                        </>
                                    )}
                                </ItemDescription>
                                <Badge
                                    variant={
                                        disk.isPrimary ? 'default' : 'outline'
                                    }
                                    className='w-fit'
                                >
                                    {disk.isPrimary ? t`Primary` : t`Data`}
                                </Badge>
                            </ItemContent>
                            <ItemActions>
                                <Actions permission='servers.manage'>
                                    {renderActions(disk)}
                                </Actions>
                            </ItemActions>
                        </Item>
                    )
                }}
            />

            {server && (
                <AddServerDiskModal
                    serverId={serverId}
                    nodeId={server.nodeId}
                    open={addOpen}
                    onOpenChange={setAddOpen}
                />
            )}

            <ResizeServerDiskModal
                serverId={serverId}
                disk={resizeDisk}
                onOpenChange={open => !open && setResizeDisk(null)}
            />

            <MoveServerDiskModal
                serverId={serverId}
                nodeId={server?.nodeId ?? null}
                disk={moveDisk}
                onOpenChange={open => !open && setMoveDisk(null)}
            />
        </>
    )
}

export default ServerDisksPanel
