import { cn } from '@/utils'

/**
 * The one mark of color in a notice, the size of a `StatusDot`'s dot. The
 * page's own button for it has the dot too, such as Restart.
 */
const NoticeDot = ({ className }: { className?: string }) => (
    <span
        aria-hidden
        data-slot={'notice-dot'}
        className={cn('bg-warning size-[7px] shrink-0 rounded-full', className)}
    />
)

export default NoticeDot
