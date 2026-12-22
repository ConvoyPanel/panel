import type { ImageDefinition } from '@/types/image.ts'

/**
 * The account a server built from the image gives its password and SSH keys
 * to: `ciuser` when the image sets one, and Administrator on Windows. Null
 * when neither says, which leaves it to the default user of the image's
 * distribution (`debian`, `ubuntu`), a name only the guest knows.
 */
export const imageLoginAccount = (
    image: Pick<ImageDefinition, 'ostype' | 'effectiveHardware'>
): string | null => {
    if (/^(win|w2k|wvista$|wxp$)/.test(image.ostype)) return 'Administrator'

    const user = image.effectiveHardware.ciuser

    return typeof user === 'string' && user !== '' ? user : null
}
