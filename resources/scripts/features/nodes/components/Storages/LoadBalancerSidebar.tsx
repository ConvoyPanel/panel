import SortableStorageCard from '@/features/nodes/components/Storages/SortableStorageCard.tsx'
import {
    storageQueries,
    updateBackupOrder,
    useStorages,
} from '@/features/nodes/storages/api.ts'
import { NodeStorage } from '@/features/nodes/types.ts'
import useDragAccessibility from '@/hooks/use-drag-accessibility.ts'
import { Route as StorageRoute } from '@/routes/_app/admin/nodes.$nodeId/storages.tsx'
import { getApiErrorReason } from '@/utils/http.ts'
import {
    DndContext,
    DragEndEvent,
    DragOverlay,
    DragStartEvent,
    closestCenter,
} from '@dnd-kit/core'
import {
    SortableContext,
    arrayMove,
    verticalListSortingStrategy,
} from '@dnd-kit/sortable'
import { Trans, useLingui } from '@lingui/react/macro'
import { IconDatabase } from '@tabler/icons-react'
import { useQueryClient } from '@tanstack/react-query'
import { useMemo, useState } from 'react'

import { Button } from '@/components/ui/Button'
import { Card, CardContent } from '@/components/ui/Card'
import {
    CollectionErrorState,
    SimpleEmptyState,
} from '@/components/ui/EmptyStates'
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/Sheet'
import Skeleton from '@/components/ui/Skeleton.tsx'
import { toast } from '@/components/ui/Toast'

const LoadBalancerSidebar = () => {
    const { t } = useLingui()
    const dragAccessibility = useDragAccessibility()
    const { nodeId } = StorageRoute.useParams()
    const { data: allStorages, isLoading, isError, refetch } = useStorages()
    const queryClient = useQueryClient()
    const [draggingStorage, setDraggingStorage] = useState<NodeStorage | null>(
        null
    )

    // Memoize the list of storages filtered and sorted for backup load balancing
    const backupStorages = useMemo(() => {
        if (!allStorages) {
            return []
        }
        // Filter for storages used for backups and sort them by their current backupOrder
        return [...allStorages]
            .filter(storage => storage.storesBackups)
            .sort(
                (a, b) =>
                    (a.backupOrder ?? Infinity) - (b.backupOrder ?? Infinity)
            ) // Handle potential null orders
    }, [allStorages])

    // Memoize the IDs of the backup storages for SortableContext
    const backupStorageIds = useMemo(
        () => backupStorages.map(s => s.id),
        [backupStorages]
    )

    const handleDragEnd = async (event: DragEndEvent) => {
        setDraggingStorage(null) // Clear the dragging state visual
        const { active, over } = event

        // Check if the drag ended over a valid drop target and the item moved
        if (over && active.id !== over.id) {
            // Find the original indices in the *filtered* backupStorages array
            const oldIndex = backupStorages.findIndex(s => s.id === active.id)
            const newIndex = backupStorages.findIndex(s => s.id === over.id)

            // Ensure both items were found in the backup list
            if (oldIndex === -1 || newIndex === -1) {
                console.error(
                    'Dragged or target item not found in backup storages'
                )
                return // Should not happen if IDs are correct
            }

            // 1. --- Calculate the new order for backup storages ---
            const reorderedBackupStorages = arrayMove(
                backupStorages,
                oldIndex,
                newIndex
            )

            // 2. --- Prepare the optimistic data for SWR ---
            // Map through the *original* full list of storages.
            // Update the backupOrder for those that are in the reorderedBackupStorages list.
            // Assign sequential order (1, 2, 3...) based on the new array position.
            const optimisticData = allStorages?.map(storage => {
                const indexInReordered = reorderedBackupStorages.findIndex(
                    bs => bs.id === storage.id
                )
                if (indexInReordered !== -1) {
                    // This storage is a backup storage, update its order
                    return {
                        ...storage,
                        backupOrder: indexInReordered + 1, // Assign order 1-based index
                    }
                } else {
                    // Not a backup storage, or not in the list for some reason, keep original
                    // Note: non-backup storages should ideally have null backupOrder from backend
                    return storage
                }
            })

            // 3. --- Extract IDs *only* for backup storages in the new order ---
            const idsToSend = reorderedBackupStorages.map(s => s.id)

            // --- Manually handle loading toast ---
            const toastId = toast.add({
                title: t`Saving the backup order`,
                type: 'loading',
            }) // Show loading toast immediately

            // 4. --- Optimistically update the cache, then roll back on error ---
            const key = storageQueries.all(Number(nodeId))
            const previous = allStorages
            queryClient.setQueryData(key, optimisticData)

            try {
                await updateBackupOrder(Number(nodeId), idsToSend)
                // Update the toast to success
                toast.add({
                    id: toastId,
                    title: t`Backup order saved`,
                    type: 'success',
                })
            } catch (error) {
                // Roll the cache back to its previous state
                queryClient.setQueryData(key, previous)
                console.error('Failed to update backup order:', error)
                // Update the toast to error
                toast.add({
                    id: toastId,
                    title: t`Couldn’t save the backup order.`,
                    description: getApiErrorReason(error),
                    type: 'error',
                })
            }
        }
    }

    const handleDragStart = (event: DragStartEvent) => {
        // Find the storage being dragged from the *backup* list
        const dragged = backupStorages.find(s => s.id === event.active.id)
        setDraggingStorage(dragged || null)
    }

    return (
        <Sheet>
            <SheetTrigger
                render={
                    <Button variant={'outline'}>
                        <Trans>Backup order</Trans>
                    </Button>
                }
            />
            <SheetContent side={'right'} className='flex flex-col'>
                <SheetHeader>
                    <SheetTitle>
                        <Trans>Backup order</Trans>
                    </SheetTitle>
                    <SheetDescription>
                        <Trans>
                            Backups go to the first storage that works and has
                            room. Drag to reorder.
                        </Trans>
                    </SheetDescription>
                </SheetHeader>
                {/* The sheet pads its own content; the 4px here, taken back
                    by the negative margin, keeps the cards' rings clear of the
                    scroll box's edge. */}
                <div className='-m-1 flex-grow overflow-y-auto p-1'>
                    {isError && !allStorages ? (
                        <Card>
                            <CardContent>
                                <CollectionErrorState onRetry={refetch} />
                            </CardContent>
                        </Card>
                    ) : isLoading ? (
                        <div className={'flex flex-col gap-1'}>
                            {Array.from({ length: 3 }).map((_, index) => (
                                <Skeleton
                                    key={index}
                                    className={'rounded-card h-12 w-full'}
                                />
                            ))}
                        </div>
                    ) : backupStorages.length === 0 ? (
                        <SimpleEmptyState
                            illustration={'none'}
                            icon={IconDatabase}
                            title={t`No backup storages`}
                            description={t`Allow backups on a storage in Proxmox to list it here.`}
                        />
                    ) : (
                        <DndContext
                            accessibility={dragAccessibility}
                            collisionDetection={closestCenter}
                            onDragStart={handleDragStart}
                            onDragEnd={handleDragEnd}
                        >
                            <SortableContext
                                items={backupStorageIds}
                                strategy={verticalListSortingStrategy}
                            >
                                <ol className={'flex flex-col gap-1'}>
                                    {backupStorages.map(storage => (
                                        <SortableStorageCard
                                            key={storage.id}
                                            storage={storage}
                                        />
                                    ))}
                                </ol>
                            </SortableContext>
                            <DragOverlay>
                                {draggingStorage ? (
                                    <SortableStorageCard
                                        storage={draggingStorage}
                                        isOverlay
                                    />
                                ) : null}
                            </DragOverlay>
                        </DndContext>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    )
}

export default LoadBalancerSidebar
