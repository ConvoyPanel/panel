import { type ClassValue, clsx } from 'clsx'
import { extendTailwindMerge } from 'tailwind-merge'

/*
 * tailwind-merge only knows Tailwind's stock scales. The redesign's type sizes,
 * elevations and radii (tailwind.config.cjs) are named, so without this it
 * reads `text-heading` as a text colour and drops it next to
 * `text-muted-foreground`, and treats `shadow-card` as a shadow colour that
 * never conflicts with `shadow-focus`. Keep these lists in step with the
 * config's `fontSize`, `boxShadow`, `borderRadius` and
 * `transitionTimingFunction`.
 */
const twMerge = extendTailwindMerge({
    extend: {
        theme: {
            text: ['resource', 'heading', 'figure', 'hint', 'meta'],
            shadow: ['card', 'tray', 'panel', 'glass', 'dialog', 'focus'],
            radius: [
                'dialog',
                'tray',
                'panel',
                'menu',
                'card',
                'control',
                'tile',
            ],
            ease: ['drawer'],
        },
    },
})

export const cn = (...inputs: ClassValue[]) => twMerge(clsx(inputs))

export type OldSizes =
    | 'B'
    | 'KiB'
    | 'MiB'
    | 'GiB'
    | 'TiB'
    | 'PiB'
    | 'EiB'
    | 'ZiB'
    | 'YiB'

export function oldFormatBytes(
    bytes: number,
    decimals = 2,
    customSize?: OldSizes
) {
    if (bytes === 0) return { size: 0, unit: 'B' }

    const k = 1024
    const sizes = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB', 'ZiB', 'YiB']
    const dm = decimals < 0 ? 0 : decimals

    const i = customSize
        ? sizes.indexOf(customSize)
        : Math.floor(Math.log(bytes) / Math.log(k))
    const size = parseFloat((bytes / Math.pow(k, i)).toFixed(dm))

    return {
        size,
        unit: sizes[i] as OldSizes,
    }
}
