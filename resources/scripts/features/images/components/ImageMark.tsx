import { ImageIconMap } from '@/features/images/components/ImageIconDisplay.tsx'
import { ImageIcon } from '@/types/image.ts'
import { cn } from '@/utils'
import { IconStack2 } from '@tabler/icons-react'

const sizes = {
    // The two-line trigger's mark: 32px, radius 8.
    md: 'size-8 rounded-control',
    // A server's name in a list (Servers board), an image group's row: 24px, radius 6.
    list: 'size-6 rounded-tile',
    // A group row in the picker: 20px, radius 6.
    sm: 'size-5 rounded-tile',
}

// What sits on the neutral tile when there is no logo: an initial, or a glyph.
const fallbacks = {
    md: 'text-sm [&_svg]:size-5',
    list: 'text-xs [&_svg]:size-4',
    sm: 'text-[11px] [&_svg]:size-3',
}

interface Props {
    icon: ImageIcon | null
    /**
     * The image's name, whose initial stands in when it has no logo. Null when
     * the image is not known at all, which shows a plain image glyph.
     */
    name: string | null
    size?: keyof typeof sizes
    className?: string
}

/**
 * An image's mark. With an OS logo, the mark is the logo, in its own colours,
 * filling the whole box. Without one, a neutral tile carries the image's
 * initial, or a plain glyph when the image is not known.
 */
const ImageMark = ({ icon, name, size = 'md', className }: Props) => {
    const Logo = icon ? ImageIconMap[icon] : undefined

    if (Logo) {
        return (
            <Logo
                aria-hidden
                className={cn('shrink-0', sizes[size], className)}
            />
        )
    }

    return (
        <span
            aria-hidden
            className={cn(
                'bg-hover text-muted-foreground grid shrink-0 place-items-center leading-none font-medium',
                sizes[size],
                fallbacks[size],
                className
            )}
        >
            {name ? (
                name.trim().charAt(0).toUpperCase()
            ) : (
                <IconStack2 stroke={1.75} />
            )}
        </span>
    )
}

export default ImageMark
