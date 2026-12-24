/**
 * An image with its group, "Rocky Linux 9". Most images carry the group's name
 * already, and "Debian Debian 13" helps nobody.
 */
export const imageLabel = (
    group: string | undefined,
    image: string | undefined
): string => {
    if (!group || !image) return image ?? group ?? ''

    return image.toLowerCase().startsWith(group.toLowerCase())
        ? image
        : `${group} ${image}`
}
