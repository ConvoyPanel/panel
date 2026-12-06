import ImageIconDisplay from '@/features/images/components/ImageIconDisplay.tsx'
import { ImageIcon } from '@/types/image.ts'
import { cn } from '@/utils'
import { IconStack2 } from '@tabler/icons-react'

const sizes = {
    // The two-line trigger's mark: 32px, radius 8, a 20px logo.
    md: 'size-8 rounded-control [&_svg]:size-5 text-sm',
    // A server's name in a list (Servers board): 24px, radius 6, a 16px logo.
    list: 'size-6 rounded-tile [&_svg]:size-4 text-xs',
    // A group row in the picker: 20px, radius 6, a 12px logo.
    sm: 'size-5 rounded-tile [&_svg]:size-3 text-[11px]',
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
 * An image's OS logo, in its own colours, on a neutral tile. An image with no
 * logo shows its initial instead.
 */
const ImageMark = ({ icon, name, size = 'md', className }: Props) => (
    <span
        aria-hidden
        className={cn(
            'bg-hover text-muted-foreground grid shrink-0 place-items-center leading-none font-medium',
            sizes[size],
            className
        )}
    >
        {icon ? (
            <ImageIconDisplay icon={icon} />
        ) : name ? (
            name.trim().charAt(0).toUpperCase()
        ) : (
            <IconStack2 stroke={1.75} />
        )}
    </span>
)

export default ImageMark
