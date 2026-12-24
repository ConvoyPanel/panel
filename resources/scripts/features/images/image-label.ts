import { isolate } from '@/utils/bidi.ts'

/**
 * An image with the family it belongs to: "Ubuntu 24.04" for "24.04" in
 * Ubuntu. A name that already starts with its family stands by itself, so
 * "Debian 12" isn't "Debian Debian 12".
 */
export const imageLabel = (
    family: string | null | undefined,
    name: string | null | undefined
): string => {
    const isNamed =
        family && name?.toLowerCase().startsWith(family.toLowerCase())

    return [isNamed ? null : family, name]
        .filter((part): part is string => Boolean(part))
        .map(isolate)
        .join(' ')
}
