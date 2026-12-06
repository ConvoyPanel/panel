import { cn } from '@/utils'
import { HTMLAttributes } from 'react'

/**
 * A placeholder block while data loads. Segment grey, so it shows on both a
 * white card and the tray. The pulse stops under reduced motion.
 */
const Skeleton = ({ className, ...props }: HTMLAttributes<HTMLDivElement>) => (
    <div
        data-slot='skeleton'
        className={cn(
            'rounded-tile',
            'bg-segment animate-pulse motion-reduce:animate-none',
            className
        )}
        {...props}
    />
)

export default Skeleton
