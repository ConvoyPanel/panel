import {
    StorageType,
    formatBytes,
    storageTitle,
} from '@/features/nodes/components/Storages/StorageCells.tsx'
import StorageConsumerTable from '@/features/nodes/components/Storages/StorageConsumerTable.tsx'
import {
    type StorageConsumer,
    deleteBackup,
    storageConsumersQuery,
    storageInventoryQuery,
} from '@/features/nodes/storages/api.ts'
import { storageCapacity } from '@/features/nodes/storages/capacity.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { deleteServer } from '@/features/servers/admin/api.ts'
import DeleteServerDialog from '@/features/servers/components/admin/DeleteServerDialog.tsx'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { Fragment, ReactNode, useState } from 'react'

import useConfirmationStore from '@/components/ui/AlertDialog/use-confirmation-store.ts'
import {
    Card,
    CardContent,
    CardDetail,
    CardHeader,
    CardTitle,
} from '@/components/ui/Card'
import useCrumbTitle from '@/components/ui/Navigation/use-crumb-title.ts'
import { SegmentedProgressBar } from '@/components/ui/Progress'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'
import { Heading } from '@/components/ui/Typography'

const Dot = () => (
    <span aria-hidden className={'bg-placeholder size-[3px] rounded-full'} />
)

/**
 * The line under the heading that belongs to it (AGENTS.md): the Proxmox ID,
 * the backend and the nodes that reach the storage, each linked to that
 * node's Storages tab, where it can be changed.
 */
const IdentityLine = ({ storage }: { storage: NodeStorage }) => (
    <div
        className={
            'text-muted-foreground flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1'
        }
    >
        {storage.displayName && (
            <>
                <span>{storage.name}</span>
                <Dot />
            </>
        )}
        <StorageType storage={storage} />
        {storage.sharedWith.map(node => (
            <Fragment key={node.id}>
                <Dot />
                <Link
                    className={
                        'hover:text-foreground underline-offset-4 hover:underline'
                    }
                    to={'/admin/nodes/$nodeId/storages'}
                    params={{ nodeId: String(node.id) }}
                >
                    {node.name}
                </Link>
            </Fragment>
        ))}
    </div>
)

/** One figure in the tile row under the meter (Node board, Allocation). */
const Tile = ({
    label,
    color,
    children,
}: {
    label: string
    /** The segment this figure is, when it is one: its colour as a dot. */
    color?: string
    children: ReactNode
}) => (
    <div className={'flex min-w-0 flex-col gap-0.5 px-4 py-3'}>
        <dt
            className={
                'text-hint text-muted-foreground flex items-center gap-1.5'
            }
        >
            {color && (
                <span
                    aria-hidden
                    className={'size-[7px] shrink-0 rounded-full'}
                    style={{ backgroundColor: color }}
                />
            )}
            {label}
        </dt>
        <dd className={'text-foreground font-medium tabular-nums'}>
            {children}
        </dd>
    </div>
)

/**
 * How full the storage is: used against total over the meter, then what is
 * left to allocate and what fills it, each a tile. The breakdown's tiles carry
 * their segment's colour, so the meter needs no legend of its own.
 */
const CapacityCard = ({ storage }: { storage: NodeStorage }) => {
    const view = storageCapacity(storage)

    if (!view.known) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>Capacity</CardTitle>
                </CardHeader>
                <CardContent>
                    <span className={'text-muted-foreground'}>
                        Proxmox hasn’t reported this storage’s capacity.
                    </span>
                </CardContent>
            </Card>
        )
    }

    const segment = (label: string) =>
        view.segments.find(item => item.label === label)

    const breakdown: { label: string; value: number; color?: string }[] = [
        {
            label: 'Server disks',
            value: storage.usages.server,
            color: segment('Server disks')?.color,
        },
        {
            label: 'Backups',
            value: storage.usages.backup,
            color: segment('Backups')?.color,
        },
        ...(view.untracked
            ? [
                  {
                      label: 'Untracked',
                      value: view.untracked,
                      color: segment('Untracked')?.color,
                  },
              ]
            : []),
        {
            label: 'Reserved',
            value: view.reserved,
            color: segment('Reserved (headroom)')?.color,
        },
    ]

    return (
        <Card>
            <CardHeader>
                <CardTitle>Capacity</CardTitle>
            </CardHeader>
            <CardContent variant={'flush'} className={'flex flex-col'}>
                <div className={'flex flex-col gap-2.5 px-4 pt-3.5 pb-4'}>
                    <div
                        className={
                            'flex flex-wrap items-baseline justify-between gap-x-4'
                        }
                    >
                        <span className={'text-muted-foreground'}>Used</span>
                        <span className={'text-muted-foreground tabular-nums'}>
                            <span className={'text-foreground font-medium'}>
                                {formatBytes(view.used)}
                            </span>{' '}
                            of {formatBytes(view.total)}
                        </span>
                    </div>
                    <SegmentedProgressBar segments={view.segments} />
                </div>
                <dl
                    className={
                        'border-hairline grid grid-cols-2 border-t @2xl:auto-cols-fr @2xl:grid-flow-col @2xl:grid-cols-none [&>*]:shadow-[inset_1px_0_0_var(--hairline)] [&>*:first-child]:shadow-none'
                    }
                >
                    <Tile label={'Free to allocate'}>
                        {view.freeForConvoy !== null
                            ? formatBytes(view.freeForConvoy)
                            : 'Unknown'}
                    </Tile>
                    {breakdown.map(item => (
                        <Tile
                            key={item.label}
                            label={item.label}
                            // On a thin store the breakdown is not drawn, so
                            // its figures have no segment to point at; nor
                            // does a figure of nothing.
                            color={item.value > 0 ? item.color : undefined}
                        >
                            {formatBytes(item.value)}
                        </Tile>
                    ))}
                </dl>
            </CardContent>
        </Card>
    )
}

/**
 * One storage, and what is filling it: a page rather than a dialog, because
 * the lists hold things an operator may delete, and a confirmation inside an
 * overlay is a dialog within a dialog. It is also linkable.
 */
const StorageDetail = ({ storageId }: { storageId: number }) => {
    const queryClient = useQueryClient()
    const confirm = useConfirmationStore(state => state.confirm)
    const [pendingServer, setPendingServer] = useState<StorageConsumer | null>(
        null
    )
    const [deleting, setDeleting] = useState(false)

    // The inventory is small and already cached by the list this page is
    // reached from, so it doubles as the lookup.
    const { data: storages } = useQuery(storageInventoryQuery)
    const storage = storages?.find(row => row.id === storageId)

    // "Storage > local-lvm", the name the heading uses.
    useCrumbTitle(storage ? storageTitle(storage) : undefined)

    const { data: consumers, isLoading } = useQuery(
        storageConsumersQuery(storageId)
    )

    const refresh = () =>
        queryClient.invalidateQueries({
            queryKey: ['admin', 'storages'],
        })

    const run = async (action: () => Promise<unknown>, done: string) => {
        setDeleting(true)

        try {
            await action()
            await refresh()
            toast.add({ title: done, type: 'success' })
        } catch (error) {
            toast.add({
                title: getApiErrorMessage(error, 'Couldn’t delete that.'),
                type: 'error',
            })
        } finally {
            setDeleting(false)
        }
    }

    const deleteBackupRow = async (row: StorageConsumer) => {
        const ok = await confirm({
            title: `Delete ${isolate(row.name)}?`,
            description:
                'Deleting this backup removes it from Proxmox. Its server can no longer be restored from it.',
            confirmText: 'Delete backup',
            confirmButton: { variant: 'destructive' },
        })

        if (ok) {
            void run(() => deleteBackup(row.routeKey), 'Backup deleted')
        }
    }

    return (
        <>
            <div className={'flex min-w-0 flex-col gap-1.5'}>
                <Heading className={'break-words'}>
                    {storage ? storageTitle(storage) : 'Storage'}
                </Heading>
                {storage && <IdentityLine storage={storage} />}
            </div>

            {storage ? (
                <CapacityCard storage={storage} />
            ) : (
                <Skeleton className={'rounded-tray h-36'} />
            )}

            {isLoading ? (
                <Skeleton className={'rounded-tray h-48'} />
            ) : (
                <>
                    <StorageConsumerTable
                        title={'Servers'}
                        rows={consumers?.servers ?? []}
                        ownerLabel={'Owner'}
                        onDelete={setPendingServer}
                    />
                    <StorageConsumerTable
                        title={'Backups'}
                        rows={consumers?.backups ?? []}
                        ownerLabel={'Server'}
                        onDelete={deleteBackupRow}
                    />
                </>
            )}

            <DeleteServerDialog
                server={pendingServer}
                details={
                    pendingServer && (
                        <CardDetail label={'Frees on this storage'}>
                            {formatBytes(pendingServer.size)}
                        </CardDetail>
                    )
                }
                onOpenChange={() => setPendingServer(null)}
                isPending={deleting}
                onConfirm={() => {
                    const server = pendingServer

                    setPendingServer(null)

                    if (server) {
                        void run(
                            () => deleteServer(server.routeKey),
                            'Server deleted'
                        )
                    }
                }}
            />
        </>
    )
}

export default StorageDetail
