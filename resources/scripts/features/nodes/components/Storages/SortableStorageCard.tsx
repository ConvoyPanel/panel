import { NodeStorage } from '@/features/nodes/types.ts'
import { cn } from '@/utils'
import { useSortable } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import { IconGripVertical } from '@tabler/icons-react'

import { Tag } from '@/components/ui/Badge'

interface Props {
    storage: NodeStorage
    isOverlay?: boolean
}

const SortableStorageCard = ({ storage, isOverlay = false }: Props) => {
    const {
        attributes,
        listeners,
        setNodeRef,
        transform,
        transition,
        isDragging,
    } = useSortable({
        id: storage.id,
    })

    const style = {
        transform: CSS.Transform.toString(transform),
        transition,
    }

    return (
        <li
            className={cn(
                'rounded-card shadow-card bg-card text-card-foreground relative flex min-h-12 cursor-grab touch-none items-center gap-2.5 py-2 pr-4 pl-3 select-none active:cursor-grabbing',
                isOverlay && 'z-10',
                isDragging && 'opacity-50'
            )}
            ref={setNodeRef}
            style={style}
            {...attributes}
            {...listeners}
        >
            <IconGripVertical
                aria-hidden
                className={'text-faint size-4 shrink-0'}
                stroke={1.75}
            />
            <div className={'flex min-w-0 flex-1 flex-col'}>
                <span className={'flex min-w-0 items-center gap-2'}>
                    <span className={'truncate font-medium'}>
                        {storage.displayName ?? storage.name}
                    </span>
                    {storage.displayName && <Tag>{storage.name}</Tag>}
                </span>
                {storage.description && (
                    <span className={'text-hint text-muted-foreground truncate'}>
                        {storage.description}
                    </span>
                )}
            </div>
        </li>
    )
}

export default SortableStorageCard
