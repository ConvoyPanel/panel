import { cn } from '@/utils'
import { type VariantProps, cva } from 'class-variance-authority'
import * as React from 'react'

/**
 * The empty state (Empty and Components boards): the isometric illustration,
 * then the heading, which is the message ("No backups"), one muted line with
 * the next action, and the actions as page-sized 34px buttons. 20px between
 * the three parts, 4px between the heading and its line. No box of its own:
 * inside a card the card is the box, on the page the panel is.
 *
 * Most call sites want `SimpleEmptyState`, which assembles these parts.
 */

const Empty = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='empty'
        className={cn(
            'flex w-full min-w-0 flex-1 flex-col items-center justify-center gap-5 px-4 py-7 text-center text-balance',
            className
        )}
        {...props}
    />
)

const EmptyHeader = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='empty-header'
        className={cn('flex max-w-sm flex-col items-center gap-1', className)}
        {...props}
    />
)

const emptyMediaVariants = cva(
    'flex shrink-0 items-center justify-center [&_svg]:pointer-events-none [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                /** An illustration (`EmptyArt`), at its own size. */
                default: 'bg-transparent',
                /** A 32px neutral tile around an icon, for a small inline empty. */
                icon: "bg-hover text-muted-foreground size-8 rounded-tile [&_svg:not([class*='size-'])]:size-4",
            },
        },
        defaultVariants: {
            variant: 'default',
        },
    }
)

const EmptyMedia = ({
    className,
    variant = 'default',
    ...props
}: React.ComponentProps<'div'> & VariantProps<typeof emptyMediaVariants>) => (
    <div
        data-slot='empty-icon'
        data-variant={variant}
        className={cn(emptyMediaVariants({ variant, className }))}
        {...props}
    />
)

/**
 * 15/22, 500, ink. The heading is the message: "No backups". `as` makes it a
 * real heading element when the empty state is what a page is about; it looks
 * the same either way.
 */
const EmptyTitle = ({
    as: Tag = 'div',
    className,
    ...props
}: React.ComponentProps<'div'> & {
    as?: 'div' | 'h1' | 'h2' | 'h3' | 'h4' | 'h5' | 'h6'
}) => (
    <Tag
        data-slot='empty-title'
        className={cn(
            'text-foreground text-[15px] leading-[22px] font-medium',
            className
        )}
        {...props}
    />
)

/** One muted line with the next action: "Create a backup of this server." */
const EmptyDescription = ({
    className,
    ...props
}: React.ComponentProps<'p'>) => (
    <div
        data-slot='empty-description'
        className={cn(
            'text-muted-foreground [&>a:hover]:text-foreground text-sm [&>a]:underline [&>a]:underline-offset-4',
            className
        )}
        {...props}
    />
)

/** The actions: 34px buttons, 8px apart, primary first. */
const EmptyContent = ({ className, ...props }: React.ComponentProps<'div'>) => (
    <div
        data-slot='empty-content'
        className={cn(
            'flex w-full max-w-sm min-w-0 flex-wrap items-center justify-center gap-2',
            className
        )}
        {...props}
    />
)

export {
    Empty,
    EmptyHeader,
    EmptyTitle,
    EmptyDescription,
    EmptyContent,
    EmptyMedia,
}
