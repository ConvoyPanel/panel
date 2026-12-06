import ImageMark from '@/features/images/components/ImageMark.tsx'
import { ImageIcon } from '@/types/image.ts'

/**
 * An image group's mark at list size: its OS logo filling a 24px box, or a
 * plain stack on a neutral tile for a group with no icon.
 */
const ImageGroupMark = ({ icon }: { icon: ImageIcon | null }) => (
    <ImageMark icon={icon} name={null} size='list' />
)

export default ImageGroupMark
