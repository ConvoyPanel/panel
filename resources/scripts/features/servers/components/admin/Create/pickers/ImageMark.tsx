import ImageIconDisplay from '@/features/images/components/ImageIconDisplay.tsx'
import { ImageIcon } from '@/types/image.ts'
import { cn } from '@/utils'

/*
 * Each OS's logo sits on a tint of its own colour (Pickers board). The tints
 * are existing tokens, so dark mode follows them; spelled out in full so
 * Tailwind's scanner sees every class.
 */
const tones: Record<ImageIcon, string> = {
    [ImageIcon.DEBIAN]: 'bg-avatar-pink text-avatar-pink-foreground',
    [ImageIcon.UBUNTU]: 'bg-warning-tint text-warning-text',
    [ImageIcon.ALMALINUX]: 'bg-avatar-purple text-avatar-purple-foreground',
    [ImageIcon.ROCKY_LINUX]: 'bg-avatar-green text-avatar-green-foreground',
    [ImageIcon.WINDOWS]: 'bg-info-tint text-info-text',
    [ImageIcon.CENTOS]: 'bg-avatar-purple text-avatar-purple-foreground',
    [ImageIcon.FEDORA]: 'bg-info-tint text-info-text',
    [ImageIcon.ALPINE_LINUX]: 'bg-avatar-teal text-avatar-teal-foreground',
    [ImageIcon.ARCH_LINUX]: 'bg-info-tint text-info-text',
}

const sizes = {
    // The two-line trigger's mark: 32px, radius 8, a 20px logo.
    md: 'size-8 rounded-control [&_svg]:size-5 text-sm',
    // A group row in the picker: 20px, radius 6, a 12px logo.
    sm: 'size-5 rounded-tile [&_svg]:size-3 text-[11px]',
}

interface Props {
    icon: ImageIcon | null
    /** The group's name, whose initial stands in when it has no logo. */
    name: string
    size?: keyof typeof sizes
    className?: string
}

/** An image group's logo on its tint, or its initial on grey. */
const ImageMark = ({ icon, name, size = 'md', className }: Props) => (
    <span
        aria-hidden
        className={cn(
            'grid shrink-0 place-items-center leading-none font-medium [&_svg:not([fill])]:fill-current',
            sizes[size],
            icon ? tones[icon] : 'bg-hover text-muted-foreground',
            className
        )}
    >
        {icon ? (
            <ImageIconDisplay icon={icon} />
        ) : (
            name.trim().charAt(0).toUpperCase()
        )}
    </span>
)

export default ImageMark
