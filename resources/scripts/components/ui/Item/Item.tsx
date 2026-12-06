import { cn } from '@/utils'
import { Slot } from '@radix-ui/react-slot'
import { type VariantProps, cva } from 'class-variance-authority'
import * as React from 'react'

import { Separator } from '@/components/ui/Separator'

/**
 * Item: a compact row primitive (ported from shadcn `item`). In a card's list
 * use the default variant inside `CardContent variant='rows'`, which draws the
 * hairlines between rows. `muted` is a panel-grey box of its own, for a row
 * that stands alone on the page rather than in a card.
 */

function ItemGroup({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            role='list'
            data-slot='item-group'
            className={cn('group/item-group flex flex-col', className)}
            {...props}
        />
    )
}

function ItemSeparator({
    className,
    ...props
}: React.ComponentProps<typeof Separator>) {
    return (
        <Separator
            data-slot='item-separator'
            orientation='horizontal'
            className={cn('my-0', className)}
            {...props}
        />
    )
}

const itemVariants = cva(
    'group/item rounded-card flex flex-wrap items-center border border-transparent text-sm transition-colors duration-100 outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 [a]:transition-colors [a]:hover:bg-panel',
    {
        variants: {
            variant: {
                default: 'bg-transparent',
                outline: 'border-border',
                muted: 'bg-panel',
            },
            size: {
                default: 'gap-4 p-4',
                sm: 'gap-2.5 px-4 py-3',
            },
        },
        defaultVariants: {
            variant: 'default',
            size: 'default',
        },
    }
)

function Item({
    className,
    variant = 'default',
    size = 'default',
    asChild = false,
    ...props
}: React.ComponentProps<'div'> &
    VariantProps<typeof itemVariants> & { asChild?: boolean }) {
    const Comp = asChild ? Slot : 'div'
    return (
        <Comp
            // Pairs with ItemGroup's role="list" so screen readers announce a
            // real list (equivalent to <ul><li>). Overridable via props.
            role='listitem'
            data-slot='item'
            data-variant={variant}
            data-size={size}
            className={cn(itemVariants({ variant, size, className }))}
            {...props}
        />
    )
}

const itemMediaVariants = cva(
    'flex shrink-0 items-center justify-center gap-2 group-has-[[data-slot=item-description]]/item:translate-y-0.5 group-has-[[data-slot=item-description]]/item:self-start [&_svg]:pointer-events-none',
    {
        variants: {
            variant: {
                default: 'bg-transparent',
                icon: "rounded-tile bg-hover text-muted-foreground size-8 [&_svg:not([class*='size-'])]:size-4",
                image: 'rounded-tile size-10 overflow-hidden [&_img]:size-full [&_img]:object-cover',
            },
        },
        defaultVariants: {
            variant: 'default',
        },
    }
)

function ItemMedia({
    className,
    variant = 'default',
    ...props
}: React.ComponentProps<'div'> & VariantProps<typeof itemMediaVariants>) {
    return (
        <div
            data-slot='item-media'
            data-variant={variant}
            className={cn(itemMediaVariants({ variant, className }))}
            {...props}
        />
    )
}

function ItemContent({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot='item-content'
            className={cn(
                'flex flex-1 flex-col gap-1 [&+[data-slot=item-content]]:flex-none',
                className
            )}
            {...props}
        />
    )
}

function ItemTitle({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot='item-title'
            className={cn(
                'flex w-fit items-center gap-2 text-sm leading-snug font-medium',
                className
            )}
            {...props}
        />
    )
}

function ItemDescription({ className, ...props }: React.ComponentProps<'p'>) {
    return (
        <p
            data-slot='item-description'
            className={cn(
                'text-muted-foreground line-clamp-2 text-sm leading-normal font-normal text-balance',
                '[&>a:hover]:text-primary [&>a]:underline [&>a]:underline-offset-4',
                className
            )}
            {...props}
        />
    )
}

function ItemActions({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot='item-actions'
            className={cn('flex items-center gap-2', className)}
            {...props}
        />
    )
}

function ItemHeader({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot='item-header'
            className={cn(
                'flex basis-full items-center justify-between gap-2',
                className
            )}
            {...props}
        />
    )
}

function ItemFooter({ className, ...props }: React.ComponentProps<'div'>) {
    return (
        <div
            data-slot='item-footer'
            className={cn(
                'flex basis-full items-center justify-between gap-2',
                className
            )}
            {...props}
        />
    )
}

export {
    Item,
    ItemMedia,
    ItemContent,
    ItemActions,
    ItemGroup,
    ItemSeparator,
    ItemTitle,
    ItemDescription,
    ItemHeader,
    ItemFooter,
}
