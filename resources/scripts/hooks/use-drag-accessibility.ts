import type { DndContextProps } from '@dnd-kit/core'
import { useLingui } from '@lingui/react/macro'

/**
 * The text dnd-kit reads out to a screen reader while a row is dragged, for
 * `DndContext`'s `accessibility`. Its own defaults are English only.
 */
const useDragAccessibility = (): DndContextProps['accessibility'] => {
    const { t } = useLingui()

    return {
        screenReaderInstructions: {
            draggable: t`To pick up a draggable item, press the space bar. While dragging, use the arrow keys to move the item. Press space again to drop the item in its new position, or press escape to cancel.`,
        },
        announcements: {
            onDragStart: ({ active }) => {
                const item = active.id
                return t`Picked up draggable item ${item}.`
            },
            onDragOver: ({ active, over }) => {
                const item = active.id
                const target = over?.id
                return target === undefined
                    ? t`Draggable item ${item} is no longer over a droppable area.`
                    : t`Draggable item ${item} was moved over droppable area ${target}.`
            },
            onDragEnd: ({ active, over }) => {
                const item = active.id
                const target = over?.id
                return target === undefined
                    ? t`Draggable item ${item} was dropped.`
                    : t`Draggable item ${item} was dropped over droppable area ${target}.`
            },
            onDragCancel: ({ active }) => {
                const item = active.id
                return t`Dragging was canceled. Draggable item ${item} was dropped.`
            },
        },
    }
}

export default useDragAccessibility
