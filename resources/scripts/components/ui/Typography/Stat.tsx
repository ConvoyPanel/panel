import { cn } from '@/utils'
import { clsx } from 'clsx'
import { ComponentPropsWithoutRef, ElementType, ReactNode } from 'react'

type StatLabelProps<T extends ElementType> = {
    as?: T
} & ComponentPropsWithoutRef<T>

/** The secondary colour for a label; its size comes from the caller or `Stat`. */
const StatLabel = <T extends ElementType = 'div'>({
    as,
    className,
    ...props
}: StatLabelProps<T>) => {
    const Component = as || 'div'

    return <Component className={cn('text-label', className)} {...props} />
}

interface StatProps extends ComponentPropsWithoutRef<'div'> {
    label: ReactNode
    value: ReactNode
    labelClassName?: string
    valueClassName?: string
}

/**
 * A 13px label over a figure (20/28, 500, tabular). The size tokens go in
 * through clsx because tailwind-merge files `text-hint`/`text-figure` as colours
 * and would drop them next to `text-foreground`.
 */
const Stat = ({
    label,
    value,
    labelClassName,
    valueClassName,
    className,
    ...props
}: StatProps) => (
    <div className={className} {...props}>
        <StatLabel className={clsx('text-hint', cn(labelClassName))}>
            {label}
        </StatLabel>
        <div
            className={clsx(
                'text-figure',
                cn('text-foreground mt-0.5 tabular-nums', valueClassName)
            )}
        >
            {value}
        </div>
    </div>
)

export { StatLabel }
export default Stat
