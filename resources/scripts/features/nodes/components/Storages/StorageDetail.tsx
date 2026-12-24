import useAdminPermission from '@/features/auth/use-admin-permission.ts'
import {
    StorageOffline,
    StorageType,
    TimesItsSize,
    formatBytes,
    storageTitle,
} from '@/features/nodes/components/Storages/StorageCells.tsx'
import StorageConsumerTable from '@/features/nodes/components/Storages/StorageConsumerTable.tsx'
import {
    STORAGE_REFRESH,
    type StorageConsumer,
    deleteBackup,
    storageConsumersQuery,
    storageInventoryQuery,
} from '@/features/nodes/storages/api.ts'
import {
    type StorageSegmentId,
    storageCapacity,
    usedTone,
} from '@/features/nodes/storages/capacity.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import { deleteServer } from '@/features/servers/admin/api.ts'
import DeleteServerDialog from '@/features/servers/components/admin/DeleteServerDialog.tsx'
import { cn } from '@/utils'
import { isolate } from '@/utils/bidi.ts'
import { getApiErrorMessage } from '@/utils/http.ts'
import { Trans, useLingui } from '@lingui/react/macro'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { Fragment, ReactNode, useState } from 'react'

import { Alert, AlertDescription } from '@/components/ui/Alert'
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
        <StorageOffline storage={storage} />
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
    /** The segment this figure is, when it is one: its color as a dot. */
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
 * free on the disk, what of it may still go to servers, and what is allocated
 * and to what, each a tile. The breakdown's tiles carry
 * their segment's color, so the meter needs no legend of its own.
 */
const CapacityCard = ({ storage }: { storage: NodeStorage }) => {
    const { t } = useLingui()
    const view = storageCapacity(storage)

    if (!view.known) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle>
                        <Trans>Capacity</Trans>
                    </CardTitle>
                </CardHeader>
                <CardContent>
                    <span className={'text-muted-foreground'}>
                        <Trans>
                            Proxmox hasn’t reported this storage’s capacity.
                        </Trans>
                    </span>
                </CardContent>
            </Card>
        )
    }

    const used = formatBytes(view.used)
    const total = formatBytes(view.total)

    // A bar of one block turns yellow or red itself. A broken-down one keeps
    // the colors its tiles go by, so there the figure says it.
    const tone = view.segments.some(item => item.id === 'used')
        ? null
        : usedTone(view.percent)

    const segmentColor = (id: StorageSegmentId) =>
        view.segments.find(item => item.id === id)?.color

    const breakdown: {
        id: StorageSegmentId
        label: string
        value: number
    }[] = [
        {
            id: 'servers',
            label: t`Server disks`,
            value: storage.usages.server,
        },
        {
            id: 'backups',
            label: t`Backups`,
            value: storage.usages.backup,
        },
        ...(view.untracked
            ? [
                  {
                      id: 'untracked' as const,
                      label: t`Untracked`,
                      value: view.untracked,
                  },
              ]
            : []),
        ...(view.reserved > 0
            ? [
                  {
                      id: 'reserved' as const,
                      label: t`Reserved`,
                      value: view.reserved,
                  },
              ]
            : []),
    ]

    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <Trans>Capacity</Trans>
                </CardTitle>
            </CardHeader>
            <CardContent variant={'flush'} className={'flex flex-col'}>
                <div className={'flex flex-col gap-2.5 px-4 pt-3.5 pb-4'}>
                    <div
                        className={
                            'flex flex-wrap items-baseline justify-between gap-x-4'
                        }
                    >
                        <span className={'text-muted-foreground'}>
                            <Trans>Used</Trans>
                        </span>
                        <span className={'text-muted-foreground tabular-nums'}>
                            <Trans>
                                <span
                                    className={cn(
                                        'text-foreground font-medium',
                                        tone === 'warning' &&
                                            'text-warning-text',
                                        tone === 'danger' && 'text-danger-text'
                                    )}
                                >
                                    {used}
                                </span>{' '}
                                of {total}
                            </Trans>
                        </span>
                    </div>
                    <SegmentedProgressBar
                        aria-label={t`Storage used`}
                        segments={view.segments}
                    />
                </div>
                {/* Each tile draws the lines above and before it, and the grid
                    cuts off the outer ones. */}
                <dl
                    className={
                        'border-hairline grid grid-cols-2 overflow-hidden border-t @2xl:auto-cols-fr @2xl:grid-flow-col @2xl:grid-cols-none [&>*]:shadow-[-1px_-1px_0_var(--hairline)] @max-2xl:[&>*:last-child:nth-child(odd)]:col-span-2'
                    }
                >
                    <Tile label={t`Free on disk`}>
                        {formatBytes(view.free)}
                    </Tile>
                    <Tile label={t`Left to allocate`}>
                        {view.leftToAllocate !== null
                            ? formatBytes(view.leftToAllocate)
                            : t`Unknown`}
                    </Tile>
                    <Tile label={t`Allocated`}>
                        <span
                            className={
                                'flex flex-wrap items-baseline gap-x-1.5'
                            }
                        >
                            {formatBytes(view.allocated)}
                            <TimesItsSize storage={storage} />
                        </span>
                    </Tile>
                    {breakdown.map(item => (
                        <Tile
                            key={item.id}
                            label={item.label}
                            // On a thin store the breakdown is not drawn, so
                            // its figures have no segment to point at; nor
                            // does a figure of nothing.
                            color={
                                item.value > 0
                                    ? segmentColor(item.id)
                                    : undefined
                            }
                        >
                            {formatBytes(item.value)}
                        </Tile>
                    ))}
                </dl>
            </CardContent>
        </Card>
    )
}

/** What Proxmox does to the backups on the storage that Convoy can't stop. */
const BackupNotices = ({ storage }: { storage: NodeStorage }) => {
    const { i18n } = useLingui()
    const nodes = new Intl.ListFormat(i18n.locale).format(
        storage.sameDatastoreOn.map(isolate)
    )
    const rule = storage.retention

    return (
        <>
            {storage.sameDatastoreOn.length > 0 && (
                <Alert variant={'destructive'}>
                    <AlertDescription>
                        <Trans>
                            {nodes} uses the same namespace on this backup
                            server. Give each node or cluster its own. Otherwise
                            the backups of servers with the same VMID end up in
                            one group and are pruned together.
                        </Trans>
                    </AlertDescription>
                </Alert>
            )}
            {rule && storage.storesBackups && (
                <Alert>
                    <AlertDescription>
                        <Trans>
                            Proxmox deletes older backups on this storage by its
                            own rule ({rule}). Locked backups are kept.
                        </Trans>
                    </AlertDescription>
                </Alert>
            )}
        </>
    )
}

/**
 * One storage, and what is filling it: a page rather than a dialog, because
 * the lists hold things an operator may delete, and a confirmation inside an
 * overlay is a dialog within a dialog. It is also linkable.
 */
const StorageDetail = ({ storageId }: { storageId: number }) => {
    const { t } = useLingui()
    const queryClient = useQueryClient()
    const confirm = useConfirmationStore(state => state.confirm)
    const [pendingServer, setPendingServer] = useState<StorageConsumer | null>(
        null
    )
    const [deleting, setDeleting] = useState(false)
    const canSeeAccounts = useAdminPermission('users.read')

    // The inventory is small and already cached by the list this page is
    // reached from, so it doubles as the lookup.
    const { data: storages } = useQuery({
        ...storageInventoryQuery,
        refetchInterval: STORAGE_REFRESH,
    })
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
                title: getApiErrorMessage(error, t`Couldn’t delete that.`),
                type: 'error',
            })
        } finally {
            setDeleting(false)
        }
    }

    const deleteBackupRow = async (row: StorageConsumer) => {
        const name = isolate(row.name)
        const ok = await confirm({
            title: t`Delete ${name}?`,
            description: t`Deleting this backup removes it from Proxmox. Its server can no longer be restored from it.`,
            confirmText: t`Delete backup`,
            confirmButton: { variant: 'destructive' },
            action: () => deleteBackup(row.routeKey),
            actionError: t`Couldn’t delete that.`,
        })

        if (!ok) return

        toast.add({ title: t`Backup deleted`, type: 'success' })
        await refresh()
    }

    return (
        <>
            <div className={'flex min-w-0 flex-col gap-1.5'}>
                <Heading className={'break-words'}>
                    {storage ? storageTitle(storage) : t`Storage`}
                </Heading>
                {storage && <IdentityLine storage={storage} />}
            </div>

            {storage && <BackupNotices storage={storage} />}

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
                        title={t`Servers`}
                        caption={t`Servers on this storage`}
                        rows={consumers?.servers ?? []}
                        sortKey={'serversSort'}
                        ownerLabel={canSeeAccounts ? t`Owner` : undefined}
                        onDelete={setPendingServer}
                    />
                    <StorageConsumerTable
                        title={t`Backups`}
                        caption={t`Backups on this storage`}
                        rows={consumers?.backups ?? []}
                        sortKey={'backupsSort'}
                        ownerLabel={t`Server`}
                        onDelete={deleteBackupRow}
                    />
                </>
            )}

            <DeleteServerDialog
                server={pendingServer}
                details={
                    pendingServer && (
                        <CardDetail label={t`Frees on this storage`}>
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
                            t`Server deleted`
                        )
                    }
                }}
            />
        </>
    )
}

export default StorageDetail
