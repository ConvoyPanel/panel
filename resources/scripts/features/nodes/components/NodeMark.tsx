import { cn } from '@/utils'
import { IconServer2 } from '@tabler/icons-react'

const sizes = {
    /** A table cell or a picker row (Dashboard and Components boards). */
    sm: 'size-5 rounded-[5px] [&_svg]:size-[13px]',
    /** A list's name column or a picker's trigger (Nodes board). */
    md: 'size-6 rounded-[5px] [&_svg]:size-4',
    /** The node card on the enroll page (Enrolled board). */
    lg: 'rounded-control size-8 [&_svg]:size-4',
}

interface Props {
    size?: keyof typeof sizes
    className?: string
}

/**
 * A node's mark: its server glyph on a neutral tile, wherever a node is named
 * beside its mark (the way an image carries its OS logo).
 */
const NodeMark = ({ size = 'sm', className }: Props) => (
    <span
        aria-hidden
        className={cn(
            'bg-hover text-muted-foreground grid shrink-0 place-items-center',
            sizes[size],
            className
        )}
    >
        <IconServer2 stroke={1.75} />
    </span>
)

export default NodeMark
