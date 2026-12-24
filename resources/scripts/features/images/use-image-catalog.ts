import { useImageGroups } from '@/features/images/api.ts'
import { imageDefinitionQueries } from '@/features/images/definitions/api.ts'
import type { ImageDefinition, ImageGroup } from '@/types/image.ts'
import { useQueries } from '@tanstack/react-query'

export interface ImageCatalogEntry {
    group: ImageGroup
    images: ImageDefinition[]
}

/** Every group with its images, the groups' own lists loaded side by side. */
export const useImageCatalog = () => {
    const { data: groups, isLoading } = useImageGroups({})
    const lists = useQueries({
        queries: (groups ?? []).map(group =>
            imageDefinitionQueries.list(group.uuid, {})
        ),
    })

    const entries: ImageCatalogEntry[] = (groups ?? []).map((group, i) => ({
        group,
        images: lists[i]?.data ?? [],
    }))

    // A list that failed to load can't tell that an image is gone.
    const isComplete = !!groups && lists.every(list => !!list.data)

    return {
        entries,
        isLoading: isLoading || lists.some(list => list.isLoading),
        /** Whether an image that a preset or form still names was deleted. */
        isDeleted: (uuid: string | null | undefined) =>
            !!uuid &&
            isComplete &&
            !entries.some(({ images }) =>
                images.some(image => image.uuid === uuid)
            ),
    }
}
