import { cn } from '@/utils'
import { clsx } from 'clsx'
import { ComponentPropsWithoutRef, ElementType } from 'react'

type TextProps<T extends ElementType> = {
    as?: T
} & ComponentPropsWithoutRef<T>

/*
 * The two small steps of the type scale. Size classes go in through clsx: tailwind-merge
 * does not know `text-hint`/`text-meta`, files them as colours and would drop them next
 * to the colour class.
 */

/** 13/20 in the secondary colour: hints under a field, table headers, footers. */
const Hint = <T extends ElementType = 'p'>({
    as,
    className,
    ...props
}: TextProps<T>) => {
    const Component = as || 'p'

    return (
        <Component
            className={clsx(
                'text-hint',
                cn('text-muted-foreground', className)
            )}
            {...props}
        />
    )
}

/** 12px faint with tabular figures: axis ticks, timestamps, IDs. */
const Meta = <T extends ElementType = 'span'>({
    as,
    className,
    ...props
}: TextProps<T>) => {
    const Component = as || 'span'

    return (
        <Component
            className={clsx(
                'text-meta',
                cn('text-faint tabular-nums', className)
            )}
            {...props}
        />
    )
}

export { Hint, Meta }
