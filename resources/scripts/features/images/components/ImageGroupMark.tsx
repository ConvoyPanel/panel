import ImageIconDisplay from '@/features/images/components/ImageIconDisplay.tsx'
import { ImageIcon } from '@/types/image.ts'
import { IconStack2 } from '@tabler/icons-react'

/**
 * An image group's mark: its OS glyph on a neutral 24px tile, the way a node
 * carries its server glyph in the nodes list. A group with no icon gets a
 * plain stack.
 */
const ImageGroupMark = ({ icon }: { icon: ImageIcon | null }) => (
    <span
        aria-hidden
        // The brand marks carry no fill of their own and would draw black on
        // the dark theme's tile; the Tabler ones are strokes and keep theirs.
        className='bg-hover text-muted-foreground grid size-6 shrink-0 place-items-center rounded-[5px] [&>svg:not(.tabler-icon)]:fill-current'
    >
        <ImageIconDisplay
            icon={icon}
            defaultIcon={IconStack2}
            className='size-4'
        />
    </span>
)

export default ImageGroupMark
