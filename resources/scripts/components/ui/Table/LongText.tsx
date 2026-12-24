import { cn } from '@/utils'

/**
 * A name, hostname or address somebody typed, in a list: cut after about 30
 * characters so one long one can't push the other columns out of the card, and
 * in full on hover. A phone row is cut at its own edge instead.
 */
const LongText = ({
    children,
    className,
}: {
    children: string | null | undefined
    className?: string
}) => (
    <bdi
        title={children ?? undefined}
        className={cn('block truncate @md:max-w-[28ch]', className)}
    >
        {children}
    </bdi>
)

export default LongText
