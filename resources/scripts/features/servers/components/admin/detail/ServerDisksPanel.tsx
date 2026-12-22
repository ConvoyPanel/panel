import { useServer } from '@/features/servers/admin/api.ts'
import AddServerDiskModal from '@/features/servers/components/admin/detail/AddServerDiskModal.tsx'
import MoveServerDiskModal from '@/features/servers/components/admin/detail/MoveServerDiskModal.tsx'
import ResizeServerDiskModal from '@/features/servers/components/admin/detail/ResizeServerDiskModal.tsx'
import {
    type ServerDisk,
    useRemoveServerDisk,
    useServerDisks,
} from '@/features/servers/disks/api.ts'
import { IconDatabaseOff, IconPlus } from '@tabler/icons-react'
import { ColumnDef } from '@tanstack/react-table'
import { AxiosError } from 'axios'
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

const errorMessage = (e: unknown, fallback: string): string =>
    e instanceof AxiosError && e.response?.data?.message
        ? e.response.data.message
        : fallback

const formatBytes = (bytes: number) => {
    const size = byteSize(bytes, { units: 'iec', precision: 2 })

    return `${size.value} ${size.unit}`
}

const ServerDisksPanel = ({ serverId }: Props) => {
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
        const confirmed = await confirm({
            title: 'Remove disk',
            description: `This detaches ${disk.interface ?? 'the disk'} and permanently destroys its data on Proxmox. This cannot be undone.`,
        })
        if (!confirmed) return

        try {
            await remove.mutateAsync(disk.id)
            toast.add({ title: 'Disk removed', type: 'success' })
        } catch (e) {
            toast.add({
                title: errorMessage(e, "Couldn't remove the disk"),
                type: 'error',
            })
        }
    }

    // The primary disk is resized on Build & limits and can't be removed, but
    // it can move like any other.
    const renderActions = (disk: ServerDisk) => (
        <>
            <DropdownMenuItem
                disabled={!!disk.movingToStorageName}
                onClick={() => setMoveDisk(disk)}
            >
                Move
            </DropdownMenuItem>
            {!disk.isPrimary && (
                <>
                    <DropdownMenuItem
                        disabled={!!disk.movingToStorageName}
                        onClick={() => setResizeDisk(disk)}
                    >
                        Resize
                    </DropdownMenuItem>
                    <DropdownMenuItem
                        variant={'destructive'}
                        disabled={!!disk.movingToStorageName}
                        onClick={() => void handleRemove(disk)}
                    >
                        Remove
                    </DropdownMenuItem>
                </>
            )}
        </>
    )

    const columns: ColumnDef<ServerDisk>[] = [
        {
            header: 'Interface',
            accessorKey: 'interface',
            cell: ({ row }) => (
                <span className='font-mono text-xs'>
                    {row.original.interface ?? (
                        <span className='text-muted-foreground'>pending</span>
                    )}
                </span>
            ),
        },
        {
            header: 'Type',
            accessorKey: 'isPrimary',
            cell: ({ row }) => (
                <Badge variant={row.original.isPrimary ? 'default' : 'outline'}>
                    {row.original.isPrimary ? 'Primary' : 'Data'}
                </Badge>
            ),
        },
        {
            header: 'Storage',
            accessorKey: 'storageName',
            cell: ({ row }) => (
                <span className={'flex flex-col'}>
                    <span>{row.original.storageName ?? '—'}</span>
                    {row.original.movingToStorageName && (
                        <span className={'text-hint text-muted-foreground'}>
                            Moving to {row.original.movingToStorageName}
                        </span>
                    )}
                </span>
            ),
        },
        {
            header: 'Size',
            accessorKey: 'size',
            cell: ({ row }) => formatBytes(row.original.size),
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
            Add disk
        </Button>
    )

    return (
        <>
            <Heading>Disks</Heading>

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
                                icon={IconDatabaseOff}
                                illustration={'storage'}
                                title='No attached disks'
                                description='Add a disk to expand this server’s storage.'
                                action={addButton}
                            />
                        </CardContent>
                    </Card>
                }
                mobileRow={row => {
                    const disk = row.original

                    return (
                        <Item variant='muted' size='sm'>
                            <ItemContent className='min-w-0'>
                                <ItemTitle className='font-mono text-xs'>
                                    {disk.interface ?? 'Pending'}
                                </ItemTitle>
                                <ItemDescription>
                                    {disk.storageName ?? 'Unknown storage'} ·{' '}
                                    {formatBytes(disk.size)}
                                    {disk.movingToStorageName && (
                                        <>
                                            {' '}
                                            · Moving to{' '}
                                            <bdi>
                                                {disk.movingToStorageName}
                                            </bdi>
                                        </>
                                    )}
                                </ItemDescription>
                                <Badge
                                    variant={
                                        disk.isPrimary ? 'default' : 'outline'
                                    }
                                    className='w-fit'
                                >
                                    {disk.isPrimary ? 'Primary' : 'Data'}
                                </Badge>
                            </ItemContent>
                            <ItemActions>
                                <Actions>{renderActions(disk)}</Actions>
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
