import { cn } from '@/utils'
import { type VariantProps, cva } from 'class-variance-authority'
import * as React from 'react'

/**
 * A pill for a condition (Installing, Suspended, Failed): 22px, radius 6,
 * 12px medium text on a tint (Components board, "Status"). Live state is not
 * a pill; it is a `StatusDot`.
 *
 * `outline` is a tag: a small outlined pill, 20px, radius 5, regular weight,
 * for labels that are data rather than state (a node's tags, a key's scope).
 * `Tag` is the same thing by name.
 *
 * `subtle` is the tag's size and weight on the neutral fill, for a value
 * quoted beside a sentence (an audit entry's detail).
 *
 * `default` and `secondary` are the neutral pill. `destructive` is `danger`.
 */
const badgeVariants = cva(
    'inline-flex shrink-0 items-center gap-1 rounded-tile px-2 text-xs leading-[22px] font-medium whitespace-nowrap [&_svg]:size-3 [&_svg]:shrink-0',
    {
        variants: {
            variant: {
                default: 'bg-hover text-muted-foreground',
                secondary: 'bg-hover text-muted-foreground',
                neutral: 'bg-hover text-muted-foreground',
                info: 'bg-info-tint text-info-text',
                success: 'bg-success-tint text-success-text',
                warning: 'bg-warning-tint text-warning-text',
                danger: 'bg-danger-tint text-danger-text',
                destructive: 'bg-danger-tint text-danger-text',
                // Takes the color of the text around it, as the boards do.
                outline:
                    'rounded-[5px] px-1.5 leading-5 font-normal shadow-[inset_0_0_0_1px_color-mix(in_srgb,var(--edge)_70%,transparent)]',
                // A tag's size on the neutral fill: a value quoted beside a
                // sentence ("display name and tags" in the Audit board).
                subtle: 'bg-hover rounded-[5px] px-1.5 leading-5 font-normal',
            },
        },
        defaultVariants: {
            variant: 'default',
        },
    }
)

export interface BadgeProps
    extends
        React.HTMLAttributes<HTMLSpanElement>,
        VariantProps<typeof badgeVariants> {}

const Badge = ({ className, variant, ...props }: BadgeProps) => (
    <span
        data-slot='badge'
        className={cn(badgeVariants({ variant }), className)}
        {...props}
    />
)

/** A tag: `<Badge variant='outline'>`, cut where a long one would fill its row. */
const Tag = ({
    className,
    children,
    ...props
}: Omit<BadgeProps, 'variant'>) => (
    <Badge
        variant={'outline'}
        className={cn('max-w-48', className)}
        title={typeof children === 'string' ? children : undefined}
        {...props}
    >
        <span className={'truncate'}>{children}</span>
    </Badge>
)

export { Badge, Tag, badgeVariants }
