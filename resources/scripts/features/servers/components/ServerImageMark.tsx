import ImageMark from '@/features/images/components/ImageMark.tsx'
import { ImageIcon } from '@/types/image.ts'

interface Props {
    /** The server's `image`: the client and admin lists carry it in their own shapes. */
    image?: { name: string; icon: `${ImageIcon}` | null } | null
}

/** The OS logo of the image a server was installed from, beside its name in a list (Servers board). */
const ServerImageMark = ({ image }: Props) => (
    <ImageMark
        size='list'
        icon={(image?.icon as ImageIcon | null | undefined) ?? null}
        name={image?.name ?? null}
    />
)

export default ServerImageMark
