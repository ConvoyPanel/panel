import { cn } from '@/utils'
import { clsx } from 'clsx'
import { ComponentPropsWithoutRef, ElementType } from 'react'

/**
 * `page` is a page's heading (24/32, 500, -0.02em). `resource` is the name of
 * the server, node or user the page is about (32/40, 500, -0.03em), the one
 * heading that is allowed to be bigger than the rest.
 */
type HeadingSize = 'page' | 'resource'

type HeadingProps<T extends ElementType> = {
    as?: T
    size?: HeadingSize
} & ComponentPropsWithoutRef<T>

/*
 * The size class goes in through clsx, not cn: tailwind-merge does not know the
 * custom `text-heading`/`text-resource` sizes, files them as text colours and
 * would drop one the moment a caller passed a colour.
 */
const sizes: Record<HeadingSize, string> = {
    page: 'text-heading',
    resource: 'text-resource',
}

const Heading = <T extends ElementType = 'h1'>({
    as,
    size = 'page',
    className,
    ...props
}: HeadingProps<T>) => {
    const Component = as || 'h1'

    return (
        <Component
            className={clsx(sizes[size], cn('text-foreground', className))}
            {...props}
        />
    )
}

export default Heading
